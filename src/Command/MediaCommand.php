<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Application;
use Magesync\Config\Host;
use Magesync\Config\ProjectConfig;
use Magesync\Media\MediaSync;
use Magesync\Project\Gitignore;
use Magesync\Remote\Ssh;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Helper\ProgressIndicator;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'media', description: 'Pull the media files of a host into the project, without caches and personal data')]
final class MediaCommand extends ProjectCommand
{
    /** rsync: some source files vanished during the transfer, such as an image replaced in the admin */
    private const RSYNC_VANISHED = 24;
    /** rsync: partial transfer, such as a source that does not exist or a file that cannot be read */
    private const RSYNC_PARTIAL = 23;

    protected function configure(): void
    {
        $this
            ->addArgument('host', InputArgument::OPTIONAL, 'Host from .magesync.yml; asked when there are several')
            ->addOption('delete', null, InputOption::VALUE_NONE, 'Also remove local media files that are gone from the server')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the command without running it')
            ->setHelp(<<<'HELP'
Pulls the media directory of the server (media.path, default pub/media/ of app_path) into pub/media of the Magento
root in the project (media.target to choose another directory). Only new and changed files are transferred, so the
next pull takes seconds. Local files are kept, unless you pass --delete.

Left out: what Magento makes again (catalog/product/cache, tmp, captcha, .thumbs) and files with personal data
(customer uploads, import/export, analytics, SQL dumps), plus media.exclude.

  magesync media                        asks the host when there are several
  magesync media production
  magesync media production --delete    a mirror of the server, except the excluded directories
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $config = $this->loadConfig();

        if (!(new TrustGuard($this->services->trustStore))->ensure($config, $input, $io)) {
            return self::FAILURE;
        }

        $hostName = $this->chooseHost($config, $input, $io);
        if ($hostName === null) {
            return self::FAILURE;
        }
        $host = $config->host($hostName);

        $target = MediaSync::target($config);
        $command = $this->services->mediaSync->build($host, $config, $config->rootDir . '/' . $target, (bool) $input->getOption('delete'));

        if ($input->getOption('dry-run')) {
            $io->text(implode(' ', array_map('escapeshellarg', $command)));
            return self::SUCCESS;
        }

        return $this->pull($config, $host, $target, $command, $io, $output);
    }

    /**
     * @param string[] $command
     */
    private function pull(ProjectConfig $config, Host $host, string $target, array $command, SymfonyStyle $io, OutputInterface $output): int
    {
        $started = microtime(true);
        $time = new \DateTimeImmutable();
        $source = Ssh::displayPath($host, $config->media->path);

        // Media is not personal data, but it is large and belongs to the server, not to the repository
        if (Gitignore::isIgnored($config->rootDir, $target) === false) {
            Gitignore::ensure($config->rootDir, $target, 'Media pulled by magesync');
            $io->text(sprintf('Added /%s/ to .gitignore', $target));
        }
        if (!is_dir($config->rootDir . '/' . $target)) {
            mkdir($config->rootDir . '/' . $target, 0755, true);
        }

        $io->text(sprintf('Pulling the media of <info>%s</info> (%s)', $host->name, $host->ssh));
        $io->text(sprintf('  %s → %s', $source, $target));
        $io->text(sprintf('  Left out: %s', implode(', ', MediaSync::excludes($config))));
        $revision = $this->readRevision($host, $io);

        $process = new Process($command);
        $process->setTimeout(null);
        [$files, $bytes] = $this->runWithProgress($process, $io, $output);

        $error = trim($process->getErrorOutput());
        $exitCode = $process->getExitCode();
        [$status, $message] = match (true) {
            $process->isSuccessful() => ['ok', null],
            $exitCode === self::RSYNC_VANISHED => ['ok', 'files removed on the server during the pull were skipped'],
            $exitCode === self::RSYNC_PARTIAL && $files === 0 && (bool) preg_match('/No such file|does not exist|not found/i', $error)
                => ['missing', sprintf('%s does not exist on %s. Set media.path in %s.', $source, $host->name, ProjectConfig::FILE_NAME)],
            default => ['failed', $this->lastLine($error) ?? sprintf('rsync exit code %d', $exitCode)],
        };

        $duration = round(microtime(true) - $started, 1);
        if ($status !== 'missing') {
            $this->writeState($config, $host, $time, $target, $status, $message, $files, $bytes, $duration, $revision?->commit, $revision?->subject);
        }

        $io->newLine();
        if ($status === 'missing') {
            $io->error($message);
            return self::FAILURE;
        }
        if ($status === 'failed') {
            $io->error(sprintf('Not all media was pulled: %s', $message));
        } elseif ($message !== null) {
            $io->note($message);
        }
        $io->definitionList(
            ['Host' => sprintf('%s (%s)', $host->name, $host->ssh . ($host->port !== null ? ':' . $host->port : ''))],
            ['Media' => $config->rootDir . '/' . $target],
            ['Transferred' => sprintf('%d new or changed files, %s', $files, Helper::formatMemory($bytes))],
            ['Deployed commit' => $revision?->commit !== null ? trim($revision->commit . ' ' . $revision->subject) : 'unknown'],
            ['Duration' => sprintf('%.1f s', $duration)],
        );

        return $status === 'failed' ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Counts the files rsync transferred from its output (--out-format "%l %n"), as the media directory is too large to
     * scan while it fills.
     *
     * @return array{0: int, 1: int} Files and bytes transferred
     */
    private function runWithProgress(Process $process, SymfonyStyle $io, OutputInterface $output): array
    {
        $files = 0;
        $bytes = 0;
        $buffer = '';
        $count = function (string $chunk) use (&$files, &$bytes, &$buffer): void {
            $buffer .= $chunk;
            while (($end = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $end);
                $buffer = substr($buffer, $end + 1);
                if (preg_match('/^(\d+) (.+[^\/])$/', $line, $match) === 1) {
                    $files++;
                    $bytes += (int) $match[1];
                }
            }
        };
        $progress = function () use (&$files, &$bytes): string {
            return sprintf('%d new or changed files, %s', $files, Helper::formatMemory($bytes));
        };

        if (!$output->isDecorated()) {
            $process->run(fn (string $type, string $chunk) => $type === Process::OUT ? $count($chunk) : null);
            $io->text('    ' . $progress());
            return [$files, $bytes];
        }

        $indicator = new ProgressIndicator($output, 'normal', 100, ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏']);
        $indicator->start('connecting and comparing');
        $process->start();
        while ($process->isRunning()) {
            $count($process->getIncrementalOutput());
            if ($files > 0) {
                $indicator->setMessage($progress());
            }
            $indicator->advance();
            usleep(100000);
        }
        $count($process->getIncrementalOutput() . "\n");
        $indicator->finish($files > 0 ? $progress() : 'up to date');

        return [$files, $bytes];
    }

    /**
     * The last pull of a host, shown by "magesync snapshots": <dest>/media/<host>.json.
     */
    private function writeState(
        ProjectConfig $config,
        Host $host,
        \DateTimeImmutable $time,
        string $target,
        string $status,
        ?string $message,
        int $files,
        int $bytes,
        float $duration,
        ?string $commit,
        ?string $subject
    ): void {
        $dir = $config->destDir() . '/media';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        Gitignore::ensure($config->rootDir, $config->dest);

        file_put_contents($dir . '/' . $host->name . '.json', json_encode([
            'pulled_at' => $time->format(DATE_ATOM),
            'magesync_version' => Application::VERSION,
            'host' => ['name' => $host->name, 'ssh' => $host->ssh, 'port' => $host->port, 'app_path' => $host->appPath],
            'revision' => ['commit' => $commit, 'subject' => $subject],
            'source' => Ssh::displayPath($host, $config->media->path),
            'target' => $target,
            'exclude' => MediaSync::excludes($config),
            'status' => $status,
            'message' => $message,
            'transferred_files' => $files,
            'transferred_size' => $bytes,
            'duration_seconds' => $duration,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    private function lastLine(string $text): ?string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));

        return $lines === [] ? null : end($lines);
    }
}

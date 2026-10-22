<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Application;
use Magesync\Config\Host;
use Magesync\Config\ProjectConfig;
use Magesync\Preset\Source;
use Magesync\Project\Gitignore;
use Magesync\Remote\Ssh;
use Magesync\Snapshot\Snapshot;
use Magesync\Snapshot\SnapshotStore;
use Magesync\Sync\Revision;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'pull', description: 'Pull the logs of a host into a new snapshot in the project')]
final class PullCommand extends ProjectCommand
{
    private const KINDS = ['logs'];

    protected function configure(): void
    {
        $this
            ->addArgument('host', InputArgument::OPTIONAL, 'Host from .magesync.yml; asked when there are several')
            ->addArgument('what', InputArgument::OPTIONAL, 'What to pull: ' . implode(', ', self::KINDS), 'logs')
            ->addOption('only', 'o', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these presets, or "files"; repeatable; asked in a terminal')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Everything of the project config, without asking')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the rsync commands without running them')
            ->setHelp(<<<'HELP'
Every pull creates a snapshot in <dest>/logs/<host>/<date-time>, with a manifest.json that records the host, the
files and the commit that ran on the host (Deployer's REVISION file, or git). Files that did not change since the
previous snapshot are hard links, and a grown log is transferred as a delta, so a snapshot costs only what changed.

  magesync pull                      asks the host and what to pull
  magesync pull production --all     pulls everything without asking
  magesync pull production -o magento -o files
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

        if (!in_array($input->getArgument('what'), self::KINDS, true)) {
            $io->error(sprintf('Cannot pull "%s" yet. Available: %s', $input->getArgument('what'), implode(', ', self::KINDS)));
            return self::FAILURE;
        }

        $sources = $this->services->presets->sourcesFor($config, $this->chooseSources($config, $input, $io));
        $store = new SnapshotStore($config->destDir() . '/logs/' . $host->name);
        $previous = $store->latest();

        if ($input->getOption('dry-run')) {
            foreach ($sources as $source) {
                $io->text(implode(' ', array_map('escapeshellarg', $this->services->rsync->build(
                    $host,
                    $source,
                    $store->dir() . '/<new snapshot>/' . $source->localDir(),
                    $this->linkDest($previous, $source)
                ))));
            }
            return self::SUCCESS;
        }

        return $this->pull($config, $host, $sources, $store, $previous, $io);
    }

    /**
     * @param Source[] $sources
     */
    private function pull(ProjectConfig $config, Host $host, array $sources, SnapshotStore $store, ?Snapshot $previous, SymfonyStyle $io): int
    {
        $started = microtime(true);
        $time = new \DateTimeImmutable();

        Gitignore::ensure($config->rootDir, $config->dest);
        $partial = $store->startPartial($time);

        $io->text(sprintf('Pulling the logs of <info>%s</info> (%s)', $host->name, $host->ssh));
        $revision = $this->readRevision($host, $io);

        $results = [];
        foreach ($sources as $source) {
            $target = $partial . '/' . $source->localDir();
            if (!is_dir($target)) {
                mkdir($target, 0700, true);
            }

            $io->text(sprintf('  %s: %s', $this->services->presets->label($source->name), Ssh::remotePath($host, $source->path)));
            $process = new Process($this->services->rsync->build($host, $source, $target, $this->linkDest($previous, $source)));
            $process->setTimeout(null);
            $process->run();

            $results[] = $this->result($host, $source, $process, $target);
        }

        if (array_filter($results, fn ($result) => $result['status'] === 'ok') === []) {
            $store->discard($partial);
            $io->error(array_merge(['Nothing was pulled:'], array_map(
                fn ($result) => sprintf('%s: %s', $result['name'], $result['error']),
                $results
            )));
            return self::FAILURE;
        }

        $files = SnapshotStore::files($partial);
        $manifest = [
            'created_at' => $time->format(DATE_ATOM),
            'magesync_version' => Application::VERSION,
            'host' => ['name' => $host->name, 'ssh' => $host->ssh, 'port' => $host->port, 'app_path' => $host->appPath],
            'revision' => ['release_path' => $revision?->releasePath, 'commit' => $revision?->commit],
            'sources' => $results,
            'total_size' => array_sum(array_column($files, 'size')),
            'duration_seconds' => round(microtime(true) - $started, 1),
            'files' => $files,
        ];
        file_put_contents(
            $partial . '/' . SnapshotStore::MANIFEST,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );

        $snapshot = $store->finish($partial);
        $removed = $store->prune($config->keep);

        $io->newLine();
        $io->table(['Source', 'Status', 'Files', 'Size'], array_map(fn ($result) => [
            $this->services->presets->label($result['name']),
            $result['status'] === 'ok' ? '<info>ok</info>' : sprintf('<comment>%s</comment>: %s', $result['status'], $result['error']),
            $result['files'],
            Helper::formatMemory($result['size']),
        ], $results));
        $io->definitionList(
            ['Snapshot' => $snapshot],
            ['Commit on host' => $revision?->commit ?? 'unknown'],
            ['Duration' => sprintf('%.1f s', $manifest['duration_seconds'])],
        );
        if ($removed !== []) {
            $io->text(sprintf('Removed %d old snapshot(s), keeping %d: %s', count($removed), $config->keep, implode(', ', $removed)));
        }

        $failed = array_filter($results, fn ($result) => $result['status'] === 'failed');

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return string[] Source names; empty for all
     */
    private function chooseSources(ProjectConfig $config, InputInterface $input, SymfonyStyle $io): array
    {
        $only = $input->getOption('only');
        if ($only !== [] || $input->getOption('all') || !$input->isInteractive()) {
            return $only;
        }

        $sources = $this->services->presets->sourcesFor($config);
        $names = array_values(array_unique(array_map(fn (Source $source) => $source->name, $sources)));
        if (count($names) === 1) {
            return [];
        }

        // The names are the answers, so "all" or "magento,files" can be typed
        $choices = ['all' => 'All of the below'];
        foreach ($names as $name) {
            $paths = array_map(
                fn (Source $source) => $source->path,
                array_filter($sources, fn (Source $source) => $source->name === $name)
            );
            $choices[$name] = sprintf('%s (%s)', $this->services->presets->label($name), implode(', ', $paths));
        }

        $question = new ChoiceQuestion('What to pull (comma separated)', $choices, 'all');
        $question->setMultiselect(true);
        $answer = array_values((array) $io->askQuestion($question));

        return in_array('all', $answer, true) ? [] : $answer;
        return array_values((array) $io->askQuestion($question));
    }

    private function readRevision(Host $host, SymfonyStyle $io): ?Revision
    {
        try {
            $revision = $this->services->revisionReader->read($host);
            $io->text(sprintf('  running: %s', $revision->commit ?? 'unknown commit'));

            return $revision;
        } catch (\RuntimeException $exception) {
            $io->warning(sprintf('Could not read the commit on %s: %s', $host->name, $exception->getMessage()));

            return null;
        }
    }

    private function linkDest(?Snapshot $previous, Source $source): ?string
    {
        if ($previous === null) {
            return null;
        }

        $dir = $previous->dir . '/' . $source->localDir();

        return is_dir($dir) ? (realpath($dir) ?: $dir) : null;
    }

    private function result(Host $host, Source $source, Process $process, string $target): array
    {
        $files = SnapshotStore::files($target);
        $error = trim($process->getErrorOutput());
        $missing = (bool) preg_match('/No such file|does not exist|not found/i', $error);

        $status = match (true) {
            $process->isSuccessful() => 'ok',
            $missing && $process->getExitCode() === 23 => 'missing',
            default => 'failed',
        };

        return [
            'name' => $source->name,
            'path' => $source->path,
            'remote' => $host->ssh . ':' . Ssh::remotePath($host, $source->path),
            'status' => $status,
            'error' => $status === 'ok' ? null : $this->lastLine($error) ?? sprintf('rsync exit code %d', $process->getExitCode()),
            'files' => count($files),
            'size' => array_sum(array_column($files, 'size')),
        ];
    }

    private function lastLine(string $text): ?string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));

        return $lines === [] ? null : end($lines);
    }
}

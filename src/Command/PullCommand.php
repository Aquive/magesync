<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Application;
use Magesync\Config\Host;
use Magesync\Config\ProjectConfig;
use Magesync\Db\DatabaseDump;
use Magesync\Db\DumpResult;
use Magesync\Db\GdprDumpConfig;
use Magesync\Preset\Source;
use Magesync\Project\Gitignore;
use Magesync\Remote\Ssh;
use Magesync\Snapshot\Snapshot;
use Magesync\Snapshot\SnapshotStore;
use Magesync\Sync\MissingSourceException;
use Magesync\Sync\Revision;
use Magesync\Sync\Since;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Helper\ProgressIndicator;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'pull', description: 'Pull the logs or an anonymized database dump of a host into a new snapshot in the project')]
final class PullCommand extends ProjectCommand
{
    private const KINDS = ['logs', 'db'];
    private const DUMP_FILE = 'dump.sql.gz';

    /** rsync: some source files vanished during the transfer, such as a log rotated by logrotate */
    private const RSYNC_VANISHED = 24;
    /** rsync: partial transfer, such as a source that does not exist */
    private const RSYNC_PARTIAL = 23;

    protected function configure(): void
    {
        $this
            ->addArgument('host', InputArgument::OPTIONAL, 'Host from .magesync.yml; asked when there are several')
            ->addArgument('what', InputArgument::OPTIONAL, 'What to pull: ' . implode(', ', self::KINDS), 'logs')
            ->addOption('only', 'o', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these presets, or "files"; repeatable')
            ->addOption('since', 's', InputOption::VALUE_REQUIRED, 'Only files changed since: 30m, 12h, 2d, 1w, 2026-10-20 or "2026-10-20 14:00"')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Everything of the project config, without asking')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the commands without running them')
            ->setHelp(<<<'HELP'
Every pull creates a snapshot in <dest>/logs/<host>/<date-time>, with a directory per preset and a manifest.json that
records the files and the deployed commit.

What is not passed is asked in a terminal: the host, what to pull and since when. With --all, or without a terminal
(-n), everything is pulled.

  magesync pull                         asks what it needs
  magesync pull production --all        everything, without asking
  magesync pull production -o nginx -s 2d
  magesync pull production -s "2026-10-20 14:00"

--since selects the files with find on the server and pulls only those. A log that changed in the period is pulled
as a whole, not only its new lines.

  magesync pull production db           an anonymized database dump

"db" runs gdpr-dump on the server with the gdpr-dump config of the project (db.config, default gdpr-dump.yaml), as
it is in your working copy, and the database connection of app/etc/env.php on the server. The dump goes to
<dest>/db/<host>/<date-time>/dump.sql.gz.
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

        if ($input->getArgument('what') === 'db') {
            if ($input->getOption('only') !== [] || $input->getOption('since') !== null) {
                $io->error('--only and --since are for logs only');
                return self::FAILURE;
            }

            return $this->pullDatabase($config, $host, $input, $io, $output);
        }

        $sources = $this->services->presets->sourcesFor($config, $this->chooseSources($config, $input, $io));
        $since = $this->chooseSince($input, $io);
        $store = new SnapshotStore($config->destDir() . '/logs/' . $host->name);
        $previous = $store->latest();

        if ($input->getOption('dry-run')) {
            foreach ($sources as $source) {
                $io->text('ssh ' . $host->ssh . ' ' . escapeshellarg($this->services->remoteFiles->script($host, $source, $since)));
                $io->text(implode(' ', array_map('escapeshellarg', $this->services->rsync->build(
                    $host,
                    $source,
                    $store->dir() . '/<new snapshot>/' . $source->localDir(),
                    $since !== null ? '<list of changed files>' : null
                ))));
            }
            return self::SUCCESS;
        }

        return $this->pull($config, $host, $sources, $since, $store, $previous, $io, $output);
    }

    /**
     * @param Source[] $sources
     */
    private function pull(
        ProjectConfig $config,
        Host $host,
        array $sources,
        ?Since $since,
        SnapshotStore $store,
        ?Snapshot $previous,
        SymfonyStyle $io,
        OutputInterface $output
    ): int {
        $started = microtime(true);
        $time = new \DateTimeImmutable();

        Gitignore::ensure($config->rootDir, $config->dest);
        $partial = $store->startPartial($time);

        $io->text(sprintf(
            'Pulling the logs of <info>%s</info> (%s)%s',
            $host->name,
            $host->ssh,
            $since !== null ? sprintf(', changed since %s', $since->from->format('Y-m-d H:i')) : ''
        ));
        $revision = $this->readRevision($host, $io);

        $results = [];
        foreach ($sources as $source) {
            $results[] = $this->pullSource($host, $source, $since, $partial . '/' . $source->localDir(), $previous, $store, $io, $output);
        }

        if (array_filter($results, fn ($result) => $result['status'] === 'ok') === []) {
            $store->discard($partial);
            $io->error(array_merge(['Nothing was pulled:'], array_map(
                fn ($result) => sprintf('%s: %s', $this->services->presets->label($result['name']), $result['message']),
                $results
            )));
            return self::FAILURE;
        }

        $files = SnapshotStore::files($partial);
        $manifest = [
            'created_at' => $time->format(DATE_ATOM),
            'magesync_version' => Application::VERSION,
            'host' => ['name' => $host->name, 'ssh' => $host->ssh, 'port' => $host->port, 'app_path' => $host->appPath],
            'revision' => ['release_path' => $revision?->releasePath, 'commit' => $revision?->commit, 'subject' => $revision?->subject],
            'since' => $since !== null ? ['value' => $since->value, 'from' => $since->from->format(DATE_ATOM)] : null,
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
            match ($result['status']) {
                'ok' => $result['message'] !== null ? sprintf('<info>ok</info>, %s', $result['message']) : '<info>ok</info>',
                default => sprintf('<comment>%s</comment>: %s', $result['status'], $result['message']),
            },
            $result['files'],
            Helper::formatMemory($result['size']),
        ], $results));
        $io->definitionList(
            ['Host' => sprintf('%s (%s)', $host->name, $host->ssh . ($host->port !== null ? ':' . $host->port : ''))],
            ['Snapshot' => $snapshot],
            ['Deployed commit' => $revision?->commit !== null ? trim($revision->commit . ' ' . $revision->subject) : 'unknown'],
            ['Duration' => sprintf('%.1f s', $manifest['duration_seconds'])],
        );
        if ($removed !== []) {
            $io->text(sprintf('Removed %d old snapshot(s), keeping %d: %s', count($removed), $config->keep, implode(', ', $removed)));
        }

        $failed = array_filter($results, fn ($result) => $result['status'] === 'failed');

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    private function pullDatabase(ProjectConfig $config, Host $host, InputInterface $input, SymfonyStyle $io, OutputInterface $output): int
    {
        $dbConfig = GdprDumpConfig::load($config->dbConfigFile());
        if (!(new TrustGuard($this->services->trustStore))->ensureDbConfig($dbConfig, $host, $input, $io)) {
            return self::FAILURE;
        }

        $dump = $this->services->databaseDump;
        $store = new SnapshotStore($config->destDir() . '/db/' . $host->name);

        if ($input->getOption('dry-run')) {
            $io->text(sprintf(
                'ssh %s %s < %s > %s',
                $host->ssh,
                escapeshellarg($dump->script($host, $config->db->gdprDump)),
                $config->db->config,
                $store->dir() . '/<new snapshot>/' . self::DUMP_FILE
            ));
            return self::SUCCESS;
        }

        $started = microtime(true);
        $time = new \DateTimeImmutable();
        $committed = $this->isCommitted($config->rootDir, $config->dbConfigFile());

        Gitignore::ensure($config->rootDir, $config->dest);
        $partial = $store->startPartial($time);

        $io->text(sprintf('Dumping the database of <info>%s</info> (%s) with gdpr-dump', $host->name, $host->ssh));
        $io->text(sprintf(
            '  Config: %s%s',
            $config->db->config,
            $committed === false ? ' <comment>(changed locally, not committed)</comment>' : ''
        ));
        $revision = $this->readRevision($host, $io);

        // The config that made the dump, also when it was not committed
        copy($config->dbConfigFile(), $partial . '/' . basename($config->db->config));
        try {
            $result = $this->runDump($dump, $host, $config->db->gdprDump, $dbConfig, $partial . '/' . self::DUMP_FILE, $io, $output);
        } catch (\Throwable $exception) {
            $store->discard($partial);
            throw $exception;
        }

        if (!$result->isSuccessful()) {
            $store->discard($partial);
            $io->error(match ($result->exitCode) {
                DatabaseDump::NO_GDPR_DUMP => sprintf(
                    'gdpr-dump is not installed on %s at %s. To install it, run this on the server as %s (or set'
                    . ' db.gdpr_dump in %s):',
                    $host->name,
                    Ssh::displayPath($host, $config->db->gdprDump),
                    $host->ssh,
                    ProjectConfig::FILE_NAME
                ),
                DatabaseDump::BROKEN_GDPR_DUMP => sprintf(
                    "gdpr-dump at %s on %s does not work:\n%s\ngdpr-dump 5 needs PHP 8.1 or newer. To install it again, run"
                    . ' this on the server as %s (or set db.gdpr_dump in %s):',
                    Ssh::displayPath($host, $config->db->gdprDump),
                    $host->name,
                    $result->error !== '' ? $result->error : 'no error message',
                    $host->ssh,
                    ProjectConfig::FILE_NAME
                ),
                DatabaseDump::NO_CONNECTION => sprintf(
                    'No database connection in %s/app/etc/env.php on %s.',
                    Ssh::displayPath($host, ''),
                    $host->name
                ),
                default => sprintf(
                    "The dump failed (exit code %d):\n%s",
                    $result->exitCode,
                    $result->error !== '' ? $result->error : 'no error message'
                ),
            });
            if (in_array($result->exitCode, [DatabaseDump::NO_GDPR_DUMP, DatabaseDump::BROKEN_GDPR_DUMP], true)) {
                // On its own line, outside the error block, so it can be copied in one piece
                $output->writeln(DatabaseDump::installCommand($host, $config->db->gdprDump), OutputInterface::OUTPUT_RAW);
                $output->writeln('');
            }
            return self::FAILURE;
        }

        $files = SnapshotStore::files($partial);
        $manifest = [
            'created_at' => $time->format(DATE_ATOM),
            'magesync_version' => Application::VERSION,
            'host' => ['name' => $host->name, 'ssh' => $host->ssh, 'port' => $host->port, 'app_path' => $host->appPath],
            'revision' => ['release_path' => $revision?->releasePath, 'commit' => $revision?->commit, 'subject' => $revision?->subject],
            'db' => [
                'config' => $config->db->config,
                'config_sha256' => hash('sha256', $dbConfig->yaml),
                'config_committed' => $committed,
                'templates' => $dbConfig->templates(),
                'gdpr_dump' => Ssh::displayPath($host, $config->db->gdprDump),
                'warnings' => $result->error !== '' ? $result->error : null,
            ],
            'total_size' => array_sum(array_column($files, 'size')),
            'duration_seconds' => round(microtime(true) - $started, 1),
            'files' => $files,
        ];
        file_put_contents(
            $partial . '/' . SnapshotStore::MANIFEST,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );

        $snapshot = $store->finish($partial);
        $removed = $store->prune($config->db->keep);

        $io->newLine();
        if ($result->error !== '') {
            $io->warning(array_merge(['gdpr-dump wrote:'], explode("\n", $result->error)));
        }
        $io->definitionList(
            ['Host' => sprintf('%s (%s)', $host->name, $host->ssh . ($host->port !== null ? ':' . $host->port : ''))],
            ['Dump' => $snapshot . '/' . self::DUMP_FILE],
            ['Size' => Helper::formatMemory($result->size) . ' (gzip)'],
            ['Deployed commit' => $revision?->commit !== null ? trim($revision->commit . ' ' . $revision->subject) : 'unknown'],
            ['Duration' => sprintf('%.1f s', $manifest['duration_seconds'])],
        );
        if ($removed !== []) {
            $io->text(sprintf('Removed %d old dump(s), keeping %d: %s', count($removed), $config->db->keep, implode(', ', $removed)));
        }

        return self::SUCCESS;
    }

    private function runDump(
        DatabaseDump $dump,
        Host $host,
        string $gdprDump,
        GdprDumpConfig $dbConfig,
        string $target,
        SymfonyStyle $io,
        OutputInterface $output
    ): DumpResult {
        $io->text(sprintf('  gdpr-dump: %s', Ssh::displayPath($host, $gdprDump)));

        if (!$output->isDecorated()) {
            $result = $dump->run($host, $gdprDump, $dbConfig, $target, fn (int $size) => null);
            $io->text('    ' . Helper::formatMemory($result->size));
            return $result;
        }

        $indicator = new ProgressIndicator($output, 'normal', 100, ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏']);
        $indicator->start('connecting');
        $lastUpdate = 0.0;
        $result = $dump->run($host, $gdprDump, $dbConfig, $target, function (int $size) use ($indicator, &$lastUpdate) {
            if (microtime(true) - $lastUpdate >= 0.1) {
                $indicator->setMessage($size > 0 ? Helper::formatMemory($size) . ' (gzip)' : 'dumping');
                $indicator->advance();
                $lastUpdate = microtime(true);
            }
        });
        $indicator->finish(Helper::formatMemory($result->size) . ' (gzip)');

        return $result;
    }

    /**
     * Whether the file is committed as it is: false when it has local changes or is not in git, null without git.
     */
    private function isCommitted(string $rootDir, string $file): ?bool
    {
        $status = new Process(['git', 'status', '--porcelain', '--', $file], $rootDir);
        $status->run();
        if (!$status->isSuccessful()) {
            return null;
        }

        $tracked = new Process(['git', 'ls-files', '--error-unmatch', '--', $file], $rootDir);
        $tracked->run();

        return $tracked->isSuccessful() && trim($status->getOutput()) === '';
    }

    /**
     * @return array{name: string, path: string, remote: string, status: string, message: ?string, files: int, size: int}
     */
    private function pullSource(
        Host $host,
        Source $source,
        ?Since $since,
        string $target,
        ?Snapshot $previous,
        SnapshotStore $store,
        SymfonyStyle $io,
        OutputInterface $output
    ): array {
        $label = $this->services->presets->label($source->name);
        $result = [
            'name' => $source->name,
            'path' => $source->path,
            'remote' => $host->ssh . ':' . Ssh::displayPath($host, $source->path),
            'status' => 'ok',
            'message' => null,
            'files' => 0,
            'size' => 0,
        ];

        if (!is_dir($target)) {
            mkdir($target, 0700, true);
        }

        $io->text(sprintf('  %s: %s', $label, Ssh::displayPath($host, $source->path)));

        // The files of the server with their size and time, to start from the previous snapshot
        try {
            $remote = $this->services->remoteFiles->list($host, $source, $since);
        } catch (MissingSourceException $exception) {
            $io->text('    <comment>not found</comment>');
            return ['status' => 'missing', 'message' => $exception->getMessage()] + $result;
        } catch (\RuntimeException $exception) {
            $io->text('    <error>failed</error>');
            return ['status' => 'failed', 'message' => $exception->getMessage()] + $result;
        }

        $filesFrom = null;
        if ($since !== null) {
            if ($remote === []) {
                $io->text(sprintf('    no changes since %s', $since->from->format('Y-m-d H:i')));
                return ['message' => 'no changes in the period'] + $result;
            }

            $filesFrom = (string) tempnam(sys_get_temp_dir(), 'magesync-files-');
            file_put_contents($filesFrom, implode("\n", array_column($remote, 'path')) . "\n");
        }

        // Start from the previous snapshot, so rsync transfers only what changed
        $previousDir = $previous !== null ? $previous->dir . '/' . $source->localDir() : null;
        if ($previousDir !== null && is_dir($previousDir)) {
            SnapshotStore::linkFiles($previousDir, $target, $remote);
        }

        try {
            $process = new Process($this->services->rsync->build($host, $source, $target, $filesFrom));
            $process->setTimeout(null);
            $this->runWithProgress($process, $target, $io, $output);
        } finally {
            if ($filesFrom !== null) {
                unlink($filesFrom);
            }
        }

        $error = trim($process->getErrorOutput());
        $exitCode = $process->getExitCode();

        $result = match (true) {
            $process->isSuccessful() => $result,
            $exitCode === self::RSYNC_VANISHED => ['message' => 'files rotated during the pull were skipped'] + $result,
            $exitCode === self::RSYNC_PARTIAL && (bool) preg_match('/No such file|does not exist|not found/i', $error)
                => ['status' => 'missing', 'message' => $this->lastLine($error)] + $result,
            default => ['status' => 'failed', 'message' => $this->lastLine($error) ?? sprintf('rsync exit code %d', $exitCode)] + $result,
        };

        // Files of the previous snapshot must not pass for files of the server
        if (!in_array($result['status'], ['ok'], true)) {
            $store->clear($target);
        }

        $files = SnapshotStore::files($target);
        $result['files'] = count($files);
        $result['size'] = array_sum(array_column($files, 'size'));

        return $result;
    }

    /**
     * Shows the files and size pulled so far, so a long pull visibly makes progress. Without a terminal only the
     * result line is written.
     */
    private function runWithProgress(Process $process, string $target, SymfonyStyle $io, OutputInterface $output): void
    {
        if (!$output->isDecorated()) {
            $process->run();
            $io->text('    ' . $this->progress($target));
            return;
        }

        $indicator = new ProgressIndicator($output, 'normal', 100, ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏']);
        $indicator->start('connecting');
        $process->start();

        $lastScan = 0.0;
        while ($process->isRunning()) {
            if (microtime(true) - $lastScan >= 1.0) {
                $indicator->setMessage($this->progress($target));
                $lastScan = microtime(true);
            }
            $indicator->advance();
            usleep(100000);
        }

        $indicator->finish($this->progress($target));
    }

    private function progress(string $target): string
    {
        $files = SnapshotStore::files($target);

        return sprintf('%d files, %s', count($files), Helper::formatMemory(array_sum(array_column($files, 'size'))));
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

        $choices = ['all' => 'All of the below'];
        foreach ($names as $name) {
            $paths = array_map(
                fn (Source $source) => $source->path,
                array_filter($sources, fn (Source $source) => $source->name === $name)
            );
            $choices[$name] = sprintf('%s (%s)', $this->services->presets->label($name), implode(', ', $paths));
        }

        $answer = (array) $io->askQuestion(NumberedChoice::multiple('What to pull (numbers or names, comma separated)', $choices, 'all'));

        return in_array('all', $answer, true) ? [] : $answer;
    }

    private function chooseSince(InputInterface $input, SymfonyStyle $io): ?Since
    {
        $value = $input->getOption('since');
        if ($value !== null) {
            try {
                return Since::parse((string) $value);
            } catch (\InvalidArgumentException $exception) {
                throw new \Symfony\Component\Console\Exception\InvalidOptionException('--since: ' . $exception->getMessage());
            }
        }

        if ($input->getOption('all') || !$input->isInteractive()) {
            return null;
        }

        $answer = $io->ask(
            'Only files changed since (30m, 12h, 2d, 1w, 2026-10-20; empty for all files)',
            null,
            fn ($answer) => $answer === null || trim((string) $answer) === '' ? null : Since::parse((string) $answer)
        );

        return $answer instanceof Since ? $answer : null;
    }

    private function readRevision(Host $host, SymfonyStyle $io): ?Revision
    {
        try {
            $revision = $this->services->revisionReader->read($host);
            $io->text(sprintf(
                '  Deployed commit on the server: %s%s%s',
                $revision->commit !== null ? substr($revision->commit, 0, 9) : 'unknown',
                $revision->releasePath !== null ? sprintf(' (release %s)', basename($revision->releasePath)) : '',
                $revision->subject !== null ? ' ' . $revision->subject : ''
            ));

            return $revision;
        } catch (\RuntimeException $exception) {
            $io->warning(sprintf('Could not read the commit on %s: %s', $host->name, $exception->getMessage()));

            return null;
        }
    }


    private function lastLine(string $text): ?string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));

        return $lines === [] ? null : end($lines);
    }
}

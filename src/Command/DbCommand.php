<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Application;
use Magesync\Config\Host;
use Magesync\Config\ProjectConfig;
use Magesync\Db\DatabaseDump;
use Magesync\Db\DumpResult;
use Magesync\Db\GdprDumpConfig;
use Magesync\Project\Gitignore;
use Magesync\Remote\Ssh;
use Magesync\Snapshot\SnapshotStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Helper\ProgressIndicator;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'db', description: 'Pull an anonymized database dump of a host, made with gdpr-dump on the server')]
final class DbCommand extends ProjectCommand
{
    private const DUMP_FILE = 'dump.sql.gz';

    protected function configure(): void
    {
        $this
            ->addArgument('host', InputArgument::OPTIONAL, 'Host from .magesync.yml; asked when there are several')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the command without running it')
            ->setHelp(<<<'HELP'
Runs gdpr-dump on the server with the gdpr-dump config of the project (db.config, default gdpr-dump.yaml), as it is
in your working copy, and the database connection of app/etc/env.php on the server. The data is anonymized before it
leaves the server. The dump goes to <dest>/db/<host>/<date-time>/dump.sql.gz.

  magesync db                           asks the host when there are several
  magesync db production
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

        return $this->dump($config, $config->host($hostName), $input, $io, $output);
    }

    private function dump(ProjectConfig $config, Host $host, InputInterface $input, SymfonyStyle $io, OutputInterface $output): int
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
}

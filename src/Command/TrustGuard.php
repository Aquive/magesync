<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Config\Host;
use Magesync\Config\ProjectConfig;
use Magesync\Db\GdprDumpConfig;
use Magesync\Trust\TrustStore;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A project config decides which servers magesync connects to with your ssh key. A config that is new or changed
 * since you last approved it (a fresh clone, a pulled commit) is shown first and needs your approval.
 *
 * The same goes for the gdpr-dump config: it runs on the server, and decides which personal data leaves it.
 */
final class TrustGuard
{
    public function __construct(private readonly TrustStore $trustStore)
    {
    }

    public function ensure(ProjectConfig $config, InputInterface $input, SymfonyStyle $io): bool
    {
        if ($this->trustStore->isTrusted($config->file())) {
            return true;
        }

        $io->warning(sprintf('%s is new or changed since you last approved it.', $config->file()));
        self::show($config, $io);

        if (!$input->isInteractive()) {
            $io->error('Check the hosts above, then run "magesync trust" to approve this config.');
            return false;
        }

        if (!$io->confirm('Connect to these hosts with your ssh key?', false)) {
            return false;
        }

        $this->trustStore->trust($config->file());

        return true;
    }

    public static function show(ProjectConfig $config, SymfonyStyle $io): void
    {
        $rows = [];
        foreach ($config->hosts as $host) {
            $rows[] = [$host->name, $host->ssh . ($host->port ? ':' . $host->port : ''), $host->appPath];
        }
        $io->table(['Host', 'SSH', 'Application root'], $rows);
        $io->text(sprintf(
            'Logs: %s',
            implode(', ', array_merge($config->presets, $config->files)) ?: '-'
        ));
        $io->text(sprintf('Database: %s, sent to %s on the server', $config->db->config, $config->db->gdprDump));
        $io->text(sprintf(
            'Media: %s, into %s%s',
            $config->media->path,
            $config->media->target ?? 'pub/media of the Magento root',
            $config->media->exclude !== [] ? sprintf(', also without %s', implode(', ', $config->media->exclude)) : ''
        ));
        $io->newLine();
    }

    public function ensureDbConfig(GdprDumpConfig $dbConfig, Host $host, InputInterface $input, SymfonyStyle $io): bool
    {
        if ($this->trustStore->isTrusted($dbConfig->file)) {
            return true;
        }

        $io->warning(sprintf(
            '%s is new or changed since you last approved it. gdpr-dump runs it on the server, and it decides which'
            . ' personal data leaves the server.',
            $dbConfig->file
        ));
        self::showDbConfig($dbConfig, $io);

        if (!$input->isInteractive()) {
            $io->error('Check the config above, then run "magesync trust" to approve it.');
            return false;
        }

        if (!$io->confirm(sprintf('Dump the database of %s with this config?', $host->name), false)) {
            return false;
        }

        $this->trustStore->trust($dbConfig->file);

        return true;
    }

    public static function showDbConfig(GdprDumpConfig $dbConfig, SymfonyStyle $io): void
    {
        foreach (explode("\n", rtrim($dbConfig->yaml)) as $line) {
            $io->writeln('  ' . OutputFormatter::escape($line));
        }
        $io->newLine();
    }
}

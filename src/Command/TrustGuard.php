<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Config\ProjectConfig;
use Magesync\Trust\TrustStore;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A project config decides which servers magesync connects to with your ssh key. A config that is new or changed
 * since you last approved it (a fresh clone, a pulled commit) is shown first and needs your approval.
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
        $io->newLine();
    }
}

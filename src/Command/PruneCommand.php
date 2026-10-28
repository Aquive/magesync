<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Snapshot\SnapshotStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'prune', description: 'Remove old snapshots, keeping the newest ones')]
final class PruneCommand extends ProjectCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('host', InputArgument::OPTIONAL, 'Host from .magesync.yml; all hosts when not passed')
            ->addOption('keep', 'k', InputOption::VALUE_REQUIRED, 'Snapshots to keep per host, of logs and of databases; default: keep and db.keep in .magesync.yml')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Remove without asking');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $config = $this->loadConfig();
        $keepOption = $input->getOption('keep') !== null ? (int) $input->getOption('keep') : null;
        if ($keepOption !== null && $keepOption < 0) {
            $io->error('--keep must be 0 or more');
            return self::FAILURE;
        }
        $keep = ['logs' => $keepOption ?? $config->keep, 'db' => $keepOption ?? $config->db->keep];

        $hosts = $input->getArgument('host') !== null
            ? [$config->host((string) $input->getArgument('host'))]
            : array_values($config->hosts);

        $stores = [];
        $rows = [];
        foreach ($hosts as $host) {
            foreach ($keep as $kind => $count) {
                $store = new SnapshotStore($config->destDir() . '/' . $kind . '/' . $host->name);
                foreach (array_keys($store->prunable($count)) as $name) {
                    $rows[] = [$host->name, $kind, $name];
                }
                $stores[] = [$store, $count];
            }
        }

        if ($rows === []) {
            $io->text(sprintf('Nothing to remove, at most %d snapshot(s) of logs and %d of databases per host.', $keep['logs'], $keep['db']));
            return self::SUCCESS;
        }

        $io->table(['Host', 'What', 'Snapshot to remove'], $rows);

        if (!$input->getOption('yes')) {
            if (!$input->isInteractive()) {
                $io->error('Pass --yes to remove these snapshots.');
                return self::FAILURE;
            }
            if (!$io->confirm(sprintf('Remove %d snapshot(s)?', count($rows)), false)) {
                return self::FAILURE;
            }
        }

        foreach ($stores as [$store, $count]) {
            $store->prune($count);
        }
        $io->success(sprintf('Removed %d snapshot(s).', count($rows)));

        return self::SUCCESS;
    }
}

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
            ->addOption('keep', 'k', InputOption::VALUE_REQUIRED, 'Snapshots to keep per host; default: keep in .magesync.yml')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Remove without asking');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $config = $this->loadConfig();
        $keep = $input->getOption('keep') !== null ? (int) $input->getOption('keep') : $config->keep;
        if ($keep < 0) {
            $io->error('--keep must be 0 or more');
            return self::FAILURE;
        }

        $hosts = $input->getArgument('host') !== null
            ? [$config->host((string) $input->getArgument('host'))]
            : array_values($config->hosts);

        $stores = [];
        $rows = [];
        foreach ($hosts as $host) {
            $store = new SnapshotStore($config->destDir() . '/logs/' . $host->name);
            foreach (array_keys($store->prunable($keep)) as $name) {
                $rows[] = [$host->name, $name];
            }
            $stores[] = $store;
        }

        if ($rows === []) {
            $io->text(sprintf('Nothing to remove, at most %d snapshot(s) per host.', $keep));
            return self::SUCCESS;
        }

        $io->table(['Host', 'Snapshot to remove'], $rows);

        if (!$input->getOption('yes')) {
            if (!$input->isInteractive()) {
                $io->error('Pass --yes to remove these snapshots.');
                return self::FAILURE;
            }
            if (!$io->confirm(sprintf('Remove %d snapshot(s)?', count($rows)), false)) {
                return self::FAILURE;
            }
        }

        foreach ($stores as $store) {
            $store->prune($keep);
        }
        $io->success(sprintf('Removed %d snapshot(s).', count($rows)));

        return self::SUCCESS;
    }
}

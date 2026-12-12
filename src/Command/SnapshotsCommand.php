<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Snapshot\SnapshotStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'snapshots', description: 'List the pulled snapshots of logs and databases, of one host or of all hosts')]
final class SnapshotsCommand extends ProjectCommand
{
    protected function configure(): void
    {
        $this->addArgument('host', InputArgument::OPTIONAL, 'Host from .magesync.yml; all hosts when not passed');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $config = $this->loadConfig();
        $hosts = $input->getArgument('host') !== null
            ? [$config->host((string) $input->getArgument('host'))]
            : array_values($config->hosts);

        $rows = [];
        foreach ($hosts as $host) {
            foreach (['logs', 'db'] as $kind) {
                foreach ((new SnapshotStore($config->destDir() . '/' . $kind . '/' . $host->name))->all() as $snapshot) {
                    $rows[] = [
                        $host->name,
                        $kind,
                        $snapshot->name,
                        $snapshot->commit() !== null ? substr($snapshot->commit(), 0, 9) : 'unknown',
                        $this->shorten($snapshot->commitSubject() ?? '', 50),
                        $kind === 'db' ? '' : $snapshot->since() ?? 'all files',
                        count($snapshot->manifest['files'] ?? []),
                        Helper::formatMemory($snapshot->totalSize()),
                        $snapshot->hasErrors() ? '<comment>incomplete</comment>' : 'ok',
                    ];
                }
            }
        }

        $media = [];
        foreach ($hosts as $host) {
            $file = $config->destDir() . '/media/' . $host->name . '.json';
            $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (is_array($state)) {
                $media[] = [
                    $host->name,
                    substr(str_replace('T', ' ', (string) ($state['pulled_at'] ?? '')), 0, 16),
                    $state['target'] ?? '',
                    isset($state['revision']['commit']) ? substr((string) $state['revision']['commit'], 0, 9) : 'unknown',
                    sprintf('%d files, %s', $state['transferred_files'] ?? 0, Helper::formatMemory((int) ($state['transferred_size'] ?? 0))),
                    ($state['status'] ?? '') === 'ok' ? 'ok' : '<comment>incomplete</comment>',
                ];
            }
        }

        if ($rows === [] && $media === []) {
            $io->text('No snapshots yet. Pull with: magesync logs, magesync db or magesync media');
            return self::SUCCESS;
        }

        if ($rows !== []) {
            $io->table(['Host', 'What', 'Snapshot', 'Commit', 'Commit message', 'Since', 'Files', 'Size', 'Status'], $rows);
            $io->text(sprintf('In %s/<logs or db>/<host>/<snapshot>', $config->destDir()));
        }
        if ($media !== []) {
            $io->table(['Host', 'Media pulled', 'Into', 'Commit', 'Transferred', 'Status'], $media);
        }

        return self::SUCCESS;
    }

    private function shorten(string $text, int $length): string
    {
        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1) . '…' : $text;
    }
}

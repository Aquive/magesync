<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Preset\Source;
use Magesync\Services;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'presets', description: 'List the log presets, built in and from ~/.config/magesync/config.yml')]
final class PresetsCommand extends Command
{
    public function __construct(private readonly Services $services)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $rows = [];
        foreach ($this->services->presets->all() as $name => $preset) {
            $rows[] = [$name, $preset['label'], implode("\n", array_map(
                fn (Source $source) => $source->path . ($source->include !== [] ? ' (' . implode(', ', $source->include) . ')' : ''),
                $preset['sources']
            )), $preset['description']];
        }

        $io->table(['Preset', 'Name', 'Paths', 'Description'], $rows);
        $io->text('A relative path is relative to app_path of the host, an absolute path is a server path.');

        return self::SUCCESS;
    }
}

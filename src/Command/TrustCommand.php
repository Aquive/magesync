<?php declare(strict_types=1);

namespace Magesync\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'trust', description: 'Approve the hosts of .magesync.yml after a clone or a change')]
final class TrustCommand extends ProjectCommand
{
    protected function configure(): void
    {
        $this->addOption('yes', 'y', InputOption::VALUE_NONE, 'Approve without asking');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $config = $this->loadConfig();

        if ($this->services->trustStore->isTrusted($config->file())) {
            $io->text(sprintf('%s is already approved.', $config->file()));
            return self::SUCCESS;
        }

        TrustGuard::show($config, $io);

        if (!$input->getOption('yes')) {
            if (!$input->isInteractive()) {
                $io->error('Pass --yes to approve this config.');
                return self::FAILURE;
            }
            if (!$io->confirm('Connect to these hosts with your ssh key?', false)) {
                return self::FAILURE;
            }
        }

        $this->services->trustStore->trust($config->file());
        $io->success(sprintf('Approved %s', $config->file()));

        return self::SUCCESS;
    }
}

<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Db\GdprDumpConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'trust', description: 'Approve .magesync.yml and the gdpr-dump config after a clone or a change')]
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
        $trustStore = $this->services->trustStore;

        $files = [];
        if (!$trustStore->isTrusted($config->file())) {
            TrustGuard::show($config, $io);
            $files[] = $config->file();
        }
        if (is_file($config->dbConfigFile()) && !$trustStore->isTrusted($config->dbConfigFile())) {
            $io->text(sprintf('%s, which gdpr-dump runs on the server:', $config->db->config));
            TrustGuard::showDbConfig(GdprDumpConfig::load($config->dbConfigFile()), $io);
            $files[] = $config->dbConfigFile();
        }

        if ($files === []) {
            $io->text(sprintf('%s is already approved.', implode(' and ', array_filter(
                [$config->file(), $config->dbConfigFile()],
                'is_file'
            ))));
            return self::SUCCESS;
        }

        if (!$input->getOption('yes')) {
            if (!$input->isInteractive()) {
                $io->error(sprintf('Pass --yes to approve %s.', implode(' and ', array_map('basename', $files))));
                return self::FAILURE;
            }
            $question = $files === [$config->file()]
                ? 'Connect to these hosts with your ssh key?'
                : sprintf('Approve %s?', implode(' and ', array_map('basename', $files)));
            if (!$io->confirm($question, false)) {
                return self::FAILURE;
            }
        }

        foreach ($files as $file) {
            $trustStore->trust($file);
            $io->success(sprintf('Approved %s', $file));
        }

        return self::SUCCESS;
    }
}

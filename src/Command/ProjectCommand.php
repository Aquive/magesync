<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Config\ProjectConfig;
use Magesync\Services;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A command that works on the project config of the current directory.
 */
abstract class ProjectCommand extends Command
{
    public function __construct(protected readonly Services $services)
    {
        parent::__construct();
    }

    protected function loadConfig(): ProjectConfig
    {
        return $this->services->configLoader->loadFrom((string) getcwd());
    }

    /**
     * The host argument; asked in a terminal when not passed, the only host when there is one.
     */
    protected function chooseHost(ProjectConfig $config, InputInterface $input, SymfonyStyle $io): ?string
    {
        $name = $input->getArgument('host');
        if ($name !== null) {
            return $config->host((string) $name)->name;
        }

        $names = array_keys($config->hosts);
        if (count($names) === 1) {
            return $names[0];
        }

        if (!$input->isInteractive()) {
            $io->error(sprintf('Pass a host: %s', implode(', ', $names)));
            return null;
        }

        return (string) $io->askQuestion(new ChoiceQuestion('Host', $names, $names[0]));
    }
}

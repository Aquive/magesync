<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Config\Host;
use Magesync\Config\ProjectConfig;
use Magesync\Services;
use Magesync\Sync\Revision;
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

    /**
     * The hosts to show or clean up: the host argument, or a choice in a terminal with "all hosts" as default. All
     * hosts without a terminal, or with one host.
     *
     * @return Host[]
     */
    protected function chooseHosts(ProjectConfig $config, InputInterface $input, SymfonyStyle $io): array
    {
        $name = $input->getArgument('host');
        if ($name !== null) {
            return [$config->host((string) $name)];
        }

        if (count($config->hosts) === 1 || !$input->isInteractive()) {
            return array_values($config->hosts);
        }

        $choices = ['all' => 'All hosts'];
        foreach ($config->hosts as $host) {
            $choices[$host->name] = sprintf('%s (%s)', $host->name, $host->ssh);
        }
        $answer = (array) $io->askQuestion(NumberedChoice::multiple('Hosts (numbers or names, comma separated)', $choices, 'all'));

        return in_array('all', $answer, true)
            ? array_values($config->hosts)
            : array_map(fn ($name) => $config->host((string) $name), $answer);
    }

    /**
     * The deployed release and commit on the host, shown and recorded in the manifest; null when it cannot be read.
     */
    protected function readRevision(Host $host, SymfonyStyle $io): ?Revision
    {
        try {
            $revision = $this->services->revisionReader->read($host);
            $io->text(sprintf(
                '  Deployed commit on the server: %s%s%s',
                $revision->commit !== null ? substr($revision->commit, 0, 9) : 'unknown',
                $revision->releasePath !== null ? sprintf(' (release %s)', basename($revision->releasePath)) : '',
                $revision->subject !== null ? ' ' . $revision->subject : ''
            ));

            return $revision;
        } catch (\RuntimeException $exception) {
            $io->warning(sprintf('Could not read the commit on %s: %s', $host->name, $exception->getMessage()));

            return null;
        }
    }
}

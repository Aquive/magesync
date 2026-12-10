<?php declare(strict_types=1);

namespace Magesync\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @deprecated "pull <host>" is "logs <host>", "pull <host> db" is "db <host>". To be removed in 1.0.
 */
#[AsCommand(name: 'pull', description: 'Deprecated: use logs or db')]
final class PullCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('host', InputArgument::OPTIONAL, 'Host from .magesync.yml')
            ->addArgument('what', InputArgument::OPTIONAL, 'logs or db', 'logs')
            ->addOption('only', 'o', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'See magesync logs')
            ->addOption('since', 's', InputOption::VALUE_REQUIRED, 'See magesync logs')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'See magesync logs')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the commands without running them')
            ->setHelp('Deprecated, to be removed in 1.0: use "magesync logs <host>" and "magesync db <host>".');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $what = (string) $input->getArgument('what');
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        if (!in_array($what, ['logs', 'db'], true)) {
            $errorOutput->writeln(sprintf('<error>Cannot pull "%s". Use magesync logs or magesync db.</error>', $what));
            return self::FAILURE;
        }

        $parameters = ['command' => $what];
        if ($input->getArgument('host') !== null) {
            $parameters['host'] = $input->getArgument('host');
        }
        if ($input->getOption('dry-run')) {
            $parameters['--dry-run'] = true;
        }
        if ($what === 'logs') {
            $parameters += array_filter([
                '--only' => $input->getOption('only'),
                '--since' => $input->getOption('since'),
                '--all' => $input->getOption('all'),
            ], fn ($value) => $value !== null && $value !== false && $value !== []);
        } elseif ($input->getOption('only') !== [] || $input->getOption('since') !== null) {
            $errorOutput->writeln('<error>--only and --since are for logs only</error>');
            return self::FAILURE;
        }

        $replacement = trim(sprintf('magesync %s %s', $what, $parameters['host'] ?? ''));
        $errorOutput->writeln(sprintf('<comment>"magesync pull" is deprecated and will be removed in 1.0. Use: %s</comment>', $replacement));

        $forwarded = new ArrayInput($parameters);
        $forwarded->setInteractive($input->isInteractive());
        if ($input instanceof StreamableInputInterface && $input->getStream() !== null) {
            $forwarded->setStream($input->getStream());
        }

        return $this->getApplication()?->find($what)->run($forwarded, $output) ?? self::FAILURE;
    }
}

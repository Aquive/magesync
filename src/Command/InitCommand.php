<?php declare(strict_types=1);

namespace Magesync\Command;

use Magesync\Config\ConfigException;
use Magesync\Config\ProjectConfig;
use Magesync\Config\Rules;
use Magesync\Deployer\DeployFileReader;
use Magesync\Project\Gitignore;
use Magesync\Services;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Yaml\Yaml;

/**
 * Everything can be passed as options. What is not passed is asked in a terminal, or taken from deploy.php and the
 * defaults with --no-interaction.
 */
#[AsCommand(name: 'init', description: 'Create .magesync.yml in this project')]
final class InitCommand extends Command
{
    public function __construct(private readonly Services $services)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Host name, such as production (instead of the hosts of deploy.php)')
            ->addOption('ssh', null, InputOption::VALUE_REQUIRED, 'user@host or an alias from ~/.ssh/config, for --host')
            ->addOption('app-path', null, InputOption::VALUE_REQUIRED, 'Application root on the server, for --host')
            ->addOption('port', null, InputOption::VALUE_REQUIRED, 'SSH port, for --host')
            ->addOption('preset', 'p', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Log preset, repeatable (see magesync presets)')
            ->addOption('file', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Extra log file or directory (ending with /), repeatable')
            ->addOption('dest', null, InputOption::VALUE_REQUIRED, 'Directory in the project for the pulled logs')
            ->addOption('keep', null, InputOption::VALUE_REQUIRED, 'Number of snapshots to keep per host')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite an existing .magesync.yml');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $root = (string) getcwd();
        $file = $root . '/' . ProjectConfig::FILE_NAME;

        if (is_file($file) && !$input->getOption('force')) {
            if (!$input->isInteractive() || !$io->confirm(sprintf('%s already exists. Overwrite it?', ProjectConfig::FILE_NAME), false)) {
                $io->error(sprintf('%s already exists. Use --force to overwrite it.', $file));
                return self::FAILURE;
            }
        }

        $hosts = $input->getOption('host') !== null || $input->getOption('ssh') !== null
            ? $this->hostFromInput($input, $io)
            : ($this->hostsFromDeployFile($root, $input, $io) ?: $this->hostFromInput($input, $io));
        if ($hosts === []) {
            return self::FAILURE;
        }

        $data = [
            'hosts' => $hosts,
            'logs' => array_filter([
                'presets' => $this->presets($root, $hosts, $input, $io),
                'files' => $input->getOption('file') ?: null,
            ]),
            'dest' => $this->askOption($input, $io, 'dest', 'Directory in the project for the pulled logs', ProjectConfig::DEFAULT_DEST),
            'keep' => (int) $this->askOption($input, $io, 'keep', 'Snapshots to keep per host', (string) ProjectConfig::DEFAULT_KEEP),
        ];

        try {
            $config = $this->services->configLoader->fromArray($data, $root);
        } catch (ConfigException $exception) {
            $io->error($exception->getMessage());
            return self::FAILURE;
        }

        $header = "# magesync: what to pull from which server. See `magesync presets` for the log presets.\n"
            . "# Only data, no commands. A changed file has to be approved again (magesync trust).\n";
        file_put_contents($file, $header . Yaml::dump($data, 4, 2));

        if (Gitignore::ensure($root, $config->dest)) {
            $io->text(sprintf('Added /%s/ to .gitignore', $config->dest));
        }

        $this->services->trustStore->trust($file);

        $io->success(sprintf('Created %s', $file));
        TrustGuard::show($config, $io);
        $io->text(sprintf('Pull the logs with: magesync logs %s', array_key_first($hosts)));

        return self::SUCCESS;
    }

    private function hostsFromDeployFile(string $root, InputInterface $input, SymfonyStyle $io): array
    {
        $deployFile = $root . '/deploy.php';
        if (!is_file($deployFile)) {
            return [];
        }

        $hosts = [];
        foreach ((new DeployFileReader())->read($deployFile) as $alias => $host) {
            $ssh = ($host['remote_user'] ? $host['remote_user'] . '@' : '') . $host['hostname'];
            $appPath = $host['deploy_path'] ? rtrim((string) $host['deploy_path'], '/') . '/current' : null;

            if ($host['computed'] !== [] || !Rules::isName($alias) || !Rules::isSsh($ssh) || !Rules::isPath($appPath)) {
                $io->warning(sprintf(
                    'Skipped host "%s" of deploy.php: %s',
                    $alias,
                    $host['computed'] !== [] ? 'computed ' . implode(', ', $host['computed']) : 'no usable hostname and deploy_path'
                ));
                continue;
            }

            $hosts[$alias] = ['ssh' => $ssh, 'app_path' => $appPath] + (is_int($host['port']) ? ['port' => $host['port']] : []);
        }

        if ($hosts === []) {
            return [];
        }

        $io->text(sprintf('Hosts in deploy.php: %s', implode(', ', array_map(
            fn ($alias, $host) => sprintf('%s (%s:%s)', $alias, $host['ssh'], $host['app_path']),
            array_keys($hosts),
            $hosts
        ))));

        if ($input->isInteractive() && !$io->confirm('Use these hosts?', true)) {
            return [];
        }

        return $hosts;
    }

    private function hostFromInput(InputInterface $input, SymfonyStyle $io): array
    {
        $name = $this->askOption($input, $io, 'host', 'Host name', 'production');
        $ssh = $this->askOption($input, $io, 'ssh', 'SSH destination (user@host or an alias from ~/.ssh/config)');
        $appPath = $this->askOption($input, $io, 'app-path', 'Application root on the server', '/data/web/magento2');
        $port = $input->getOption('port');

        if ($name === null || $ssh === null || $appPath === null) {
            $io->error('No hosts in deploy.php. Pass --host, --ssh and --app-path, or run init in a terminal.');
            return [];
        }

        return [$name => ['ssh' => $ssh, 'app_path' => $appPath] + ($port !== null ? ['port' => (int) $port] : [])];
    }

    /**
     * @return string[]
     */
    private function presets(string $root, array $hosts, InputInterface $input, SymfonyStyle $io): array
    {
        if ($input->getOption('preset') !== []) {
            return array_values($input->getOption('preset'));
        }

        $detected = [];
        if (is_file($root . '/bin/magento') || is_file($root . '/app/etc/di.xml')) {
            $detected[] = 'magento';
        }
        foreach ($hosts as $host) {
            if (str_contains($host['ssh'], 'hypernode')) {
                $detected[] = 'nginx';
                $detected[] = 'hypernode-incidents';
                break;
            }
        }
        $detected = $detected ?: ['magento'];

        if (!$input->isInteractive()) {
            return $detected;
        }

        $available = $this->services->presets->all();
        $choices = array_map(fn ($preset) => sprintf('%s: %s', $preset['label'], $preset['description']), $available);
        // An own preset named "all" is still chosen by its number
        $choices = (isset($choices['all']) ? [] : ['all' => 'All of the below']) + $choices;
        $question = NumberedChoice::multiple('Log presets (numbers or names, comma separated)', $choices, implode(',', $detected));

        $answer = (array) $io->askQuestion($question);

        return in_array('all', $answer, true) && !isset($available['all']) ? array_keys($available) : $answer;
    }

    private function askOption(InputInterface $input, SymfonyStyle $io, string $option, string $question, ?string $default = null): ?string
    {
        $value = $input->getOption($option);
        if ($value !== null) {
            return (string) $value;
        }

        if (!$input->isInteractive()) {
            return $default;
        }

        $answer = $io->ask($question, $default);

        return $answer !== null && $answer !== '' ? (string) $answer : null;
    }
}

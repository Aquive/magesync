<?php declare(strict_types=1);

namespace Magesync\Tests\Integration;

use Magesync\Application;
use Magesync\Services;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Pulls with the real rsync from a "server" in a temporary directory. tests/fixtures/fake-ssh stands in for ssh: it
 * runs the remote side of rsync and the remote commands locally, in $FAKE_REMOTE_HOME.
 */
class LogsTest extends TestCase
{
    private const COMMIT = '149063c1c0123456789abcdef0123456789abcde';

    private string $base;
    private string $home;
    private string $serverLogs;
    private string $project;
    private string $previousDir;
    private string $commit = self::COMMIT;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/magesync-it-' . uniqid();
        $this->home = $this->base . '/server-home';
        $this->serverLogs = $this->base . '/server-var-log-nginx';
        $this->project = $this->base . '/project';

        // The server: a Deployer layout with a current symlink, and server logs outside the application
        mkdir($this->home . '/shop/releases/7/var/log', 0777, true);
        // Deployer keeps a mirror of the repository in <deploy_path>/.dep/repo
        $source = $this->base . '/source-repo';
        exec(sprintf(
            'git init -q %1$s && git -C %1$s -c user.name=t -c user.email=t@t commit -q --allow-empty -m %2$s'
            . ' && git clone -q --mirror %1$s %3$s && git -C %1$s rev-parse HEAD',
            escapeshellarg($source),
            escapeshellarg('Log the checkout address flow'),
            escapeshellarg($this->home . '/shop/.dep/repo')
        ), $output);
        $this->commit = trim((string) end($output));
        file_put_contents($this->home . '/shop/releases/7/REVISION', $this->commit . "\n");
        file_put_contents($this->home . '/shop/releases/7/var/log/system.log', "line 1\n");
        file_put_contents($this->home . '/shop/releases/7/var/log/exception.log', "exception\n");
        symlink($this->home . '/shop/releases/7', $this->home . '/shop/current');
        mkdir($this->serverLogs, 0777, true);
        file_put_contents($this->serverLogs . '/access.log', "GET /\n");
        file_put_contents($this->serverLogs . '/access.log.2.gz', 'gz');
        file_put_contents($this->serverLogs . '/other.log', "not pulled\n");

        // An own preset with an absolute server path
        mkdir($this->base . '/global');
        file_put_contents($this->base . '/global/config.yml', sprintf(
            "presets:\n  server-nginx:\n    - path: %s/\n      include: ['access.log*', 'error.log*']\n",
            $this->serverLogs
        ));

        mkdir($this->project);
        $this->writeConfig(2);

        // Symfony Process passes on the variables of $_SERVER and $_ENV, not those of putenv() alone
        $this->setEnv('MAGESYNC_HOME', $this->base . '/global');
        $this->setEnv('MAGESYNC_SSH', (string) realpath(__DIR__ . '/../fixtures/fake-ssh'));
        $this->setEnv('FAKE_REMOTE_HOME', $this->home);

        $this->previousDir = (string) getcwd();
        chdir($this->project);
    }

    protected function tearDown(): void
    {
        chdir($this->previousDir);
        foreach (['MAGESYNC_HOME', 'MAGESYNC_SSH', 'FAKE_REMOTE_HOME'] as $name) {
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    public function testRefusesAConfigThatIsNotApproved(): void
    {
        $tester = $this->command('logs');

        $this->assertSame(1, $tester->execute(['host' => 'production'], ['interactive' => false]));
        $this->assertStringContainsString('magesync trust', $tester->getDisplay());
        $this->assertDirectoryDoesNotExist($this->project . '/magesync');
    }

    public function testPullsTheLogsIntoASnapshotWithTheCommit(): void
    {
        $this->trust();

        $tester = $this->command('logs');
        $this->assertSame(0, $tester->execute(['host' => 'production'], ['interactive' => false]), $tester->getDisplay());

        $snapshot = $this->snapshots()[0];
        $this->assertSame("line 1\n", file_get_contents($snapshot . '/magento-logs/system.log'));
        $this->assertFileExists($snapshot . '/magento-logs/exception.log');
        $this->assertFileExists($snapshot . '/server-nginx/access.log');
        $this->assertFileExists($snapshot . '/server-nginx/access.log.2.gz');
        $this->assertFileDoesNotExist($snapshot . '/server-nginx/other.log', 'only the include patterns');

        $manifest = json_decode((string) file_get_contents($snapshot . '/manifest.json'), true);
        $this->assertSame($this->commit, $manifest['revision']['commit']);
        $this->assertSame('Log the checkout address flow', $manifest['revision']['subject'], 'from the repository Deployer keeps');
        $this->assertStringContainsString('Log the checkout address flow', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/Host\s+production \(app@shop\.example\)/', $tester->getDisplay());
        $this->assertStringEndsWith('/shop/releases/7', $manifest['revision']['release_path']);
        $this->assertSame(['ok', 'ok', 'missing'], array_column($manifest['sources'], 'status'), 'a missing file is reported, not fatal');
        $this->assertCount(4, $manifest['files']);
        $this->assertStringContainsString('/magesync/', (string) file_get_contents($this->project . '/.gitignore'));
    }

    public function testLinksUnchangedFilesAndKeepsTheNewestSnapshots(): void
    {
        $this->trust();

        $this->pull();
        sleep(1);
        file_put_contents($this->home . '/shop/current/var/log/system.log', "line 2\n", FILE_APPEND);
        $this->pull();

        [$newest, $previous] = $this->snapshots();
        $this->assertSame("line 1\nline 2\n", file_get_contents($newest . '/magento-logs/system.log'));
        $this->assertSame("line 1\n", file_get_contents($previous . '/magento-logs/system.log'), 'an older snapshot does not change');
        $this->assertSame(
            fileinode($previous . '/magento-logs/exception.log'),
            fileinode($newest . '/magento-logs/exception.log'),
            'an unchanged file is a hard link to the previous snapshot'
        );

        sleep(1);
        unlink($this->home . '/shop/current/var/log/exception.log');
        $this->pull();
        $this->assertCount(2, $this->snapshots(), 'keep: 2');
        $this->assertFileDoesNotExist($this->snapshots()[0] . '/magento-logs/exception.log', 'a log gone from the server is not kept');
        $this->assertFileExists($this->snapshots()[1] . '/magento-logs/exception.log', 'the previous snapshot keeps it');
    }

    public function testLinksALogThatRotationRenamed(): void
    {
        $this->trust();
        file_put_contents($this->serverLogs . '/access.log.3.gz', 'oldest');

        foreach ([[], ['--since' => '1d']] as $options) {
            $this->pull($options);
            sleep(1);
            // Hourly rotation on the server: every rotated log moves up one number, with its size and time
            rename($this->serverLogs . '/access.log.3.gz', $this->serverLogs . '/access.log.4.gz');
            rename($this->serverLogs . '/access.log.2.gz', $this->serverLogs . '/access.log.3.gz');
            $this->pull($options);

            [$newest, $previous] = $this->snapshots();
            $this->assertSame('oldest', file_get_contents($newest . '/server-nginx/access.log.4.gz'));
            $this->assertSame(
                fileinode($previous . '/server-nginx/access.log.3.gz'),
                fileinode($newest . '/server-nginx/access.log.4.gz'),
                'the renamed log is a hard link, not pulled again'
            );
            $this->assertSame(fileinode($previous . '/server-nginx/access.log.2.gz'), fileinode($newest . '/server-nginx/access.log.3.gz'));
            $this->assertFileDoesNotExist($newest . '/server-nginx/access.log.2.gz');

            // The next round starts from the same names
            rename($this->serverLogs . '/access.log.3.gz', $this->serverLogs . '/access.log.2.gz');
            rename($this->serverLogs . '/access.log.4.gz', $this->serverLogs . '/access.log.3.gz');
            sleep(1);
        }
    }

    public function testDoesNotKeepTheFilesOfThePreviousSnapshotForAMissingSource(): void
    {
        $this->trust();
        $this->pull();
        sleep(1);
        exec('rm -rf ' . escapeshellarg($this->serverLogs));

        $tester = $this->command('logs');
        $this->assertSame(0, $tester->execute(['host' => 'production'], ['interactive' => false]), $tester->getDisplay());

        $this->assertSame([], glob($this->snapshots()[0] . '/server-nginx/*'));
    }

    public function testAsksWhatItNeedsInATerminal(): void
    {
        $this->writeConfig(2, ['acceptance' => ['ssh' => 'app@shopacc', 'app_path' => '/nowhere']]);

        $tester = $this->command('logs');
        $tester->setInputs(['yes', 'production', '1', '']);
        $this->assertSame(0, $tester->execute([]), $tester->getDisplay());

        $display = $tester->getDisplay();
        $this->assertStringContainsString('Connect to these hosts with your ssh key?', $display);
        $this->assertStringContainsString('What to pull', $display);
        $snapshot = $this->snapshots()[0];
        $this->assertFileExists($snapshot . '/magento-logs/system.log');
        $this->assertDirectoryDoesNotExist($snapshot . '/server-nginx', 'only the chosen preset');
    }

    public function testPullsEverythingWhenTheQuestionIsAnsweredWithEnter(): void
    {
        $this->trust();

        $tester = $this->command('logs');
        $tester->setInputs(['', '']);
        $this->assertSame(0, $tester->execute(['host' => 'production']), $tester->getDisplay());

        $this->assertStringContainsString('[0] All of the below', $tester->getDisplay());
        $snapshot = $this->snapshots()[0];
        $this->assertFileExists($snapshot . '/magento-logs/system.log');
        $this->assertFileExists($snapshot . '/server-nginx/access.log');
    }

    public function testAcceptsNumbersAndNamesTogether(): void
    {
        $this->trust();

        $tester = $this->command('logs');
        $tester->setInputs(['9', 'magento,2', '']);
        $this->assertSame(0, $tester->execute(['host' => 'production']), $tester->getDisplay());

        $this->assertStringContainsString('"9" is not one of the options', $tester->getDisplay(), 'asks again');
        $snapshot = $this->snapshots()[0];
        $this->assertFileExists($snapshot . '/magento-logs/system.log');
        $this->assertFileExists($snapshot . '/server-nginx/access.log');
    }

    public function testPullsOnlyTheFilesChangedSince(): void
    {
        $this->trust();
        touch($this->home . '/shop/current/var/log/exception.log', strtotime('-3 days'));
        touch($this->serverLogs . '/access.log.2.gz', strtotime('-3 days'));

        $tester = $this->command('logs');
        $this->assertSame(0, $tester->execute(['host' => 'production', '--since' => '1d'], ['interactive' => false]), $tester->getDisplay());

        $snapshot = $this->snapshots()[0];
        $this->assertFileExists($snapshot . '/magento-logs/system.log');
        $this->assertFileDoesNotExist($snapshot . '/magento-logs/exception.log');
        $this->assertFileExists($snapshot . '/server-nginx/access.log');
        $this->assertFileDoesNotExist($snapshot . '/server-nginx/access.log.2.gz');
        $this->assertFileDoesNotExist($snapshot . '/server-nginx/other.log', 'the include patterns still apply');

        $manifest = json_decode((string) file_get_contents($snapshot . '/manifest.json'), true);
        $this->assertSame('1d', $manifest['since']['value']);
        $this->assertSame(['ok', 'ok', 'missing'], array_column($manifest['sources'], 'status'));
    }

    public function testReportsASourceWithoutChangesInThePeriod(): void
    {
        $this->trust();
        touch($this->serverLogs . '/access.log', strtotime('-3 days'));
        touch($this->serverLogs . '/access.log.2.gz', strtotime('-3 days'));

        $tester = $this->command('logs');
        $this->assertSame(0, $tester->execute(['host' => 'production', '--since' => '2h'], ['interactive' => false]), $tester->getDisplay());

        $this->assertStringContainsString('no changes in the period', $tester->getDisplay());
    }

    public function testAsksSinceWhenInATerminal(): void
    {
        $this->trust();
        touch($this->home . '/shop/current/var/log/exception.log', strtotime('-3 days'));

        $tester = $this->command('logs');
        $tester->setInputs(['1', 'last week', '2d']);
        $this->assertSame(0, $tester->execute(['host' => 'production']), $tester->getDisplay());

        $this->assertStringContainsString('"last week" is not a period or date', $tester->getDisplay(), 'asks again');
        $this->assertFileDoesNotExist($this->snapshots()[0] . '/magento-logs/exception.log');
    }

    public function testRejectsAnInvalidSinceOption(): void
    {
        $this->trust();

        $this->expectExceptionMessage('--since: "soon" is not a period or date');

        $this->command('logs')->execute(['host' => 'production', '--since' => 'soon'], ['interactive' => false]);
    }

    public function testTreatsARotatedLogAsAWarning(): void
    {
        $this->trust();
        $this->setEnv('MAGESYNC_RSYNC', (string) realpath(__DIR__ . '/../fixtures/rsync-vanished'));

        try {
            $tester = $this->command('logs');
            $this->assertSame(0, $tester->execute(['host' => 'production', '-o' => ['magento']], ['interactive' => false]), $tester->getDisplay());
        } finally {
            putenv('MAGESYNC_RSYNC');
            unset($_SERVER['MAGESYNC_RSYNC'], $_ENV['MAGESYNC_RSYNC']);
        }

        $this->assertStringContainsString('files rotated during the pull were skipped', $tester->getDisplay());
        $this->assertStringContainsString('Magento logs: ~/shop/current/var/log/', $tester->getDisplay(), 'the full path');
        $this->assertStringContainsString('2 files', $tester->getDisplay(), 'the progress line');
        $this->assertFileExists($this->snapshots()[0] . '/magento-logs/system.log');
    }

    public function testPullIsADeprecatedAliasOfLogs(): void
    {
        $this->writeConfig(2);
        $this->trust();

        $tester = $this->command('pull');
        $this->assertSame(0, $tester->execute(['host' => 'production', '--only' => ['magento']], ['interactive' => false]), $tester->getDisplay());

        $this->assertStringContainsString('"magesync pull" is deprecated and will be removed in 1.0. Use: magesync logs production', $tester->getDisplay());
        $this->assertFileExists($this->snapshots()[0] . '/magento-logs/system.log');
        $this->assertDirectoryDoesNotExist($this->snapshots()[0] . '/server-nginx', '--only is passed on');
    }

    public function testNeedsTheHostWithoutATerminal(): void
    {
        $this->writeConfig(2, ['acceptance' => ['ssh' => 'app@shopacc', 'app_path' => '/nowhere']]);
        $this->trust();

        $tester = $this->command('logs');

        $this->assertSame(1, $tester->execute([], ['interactive' => false]));
        $this->assertStringContainsString('Pass a host: production, acceptance', $tester->getDisplay());
    }

    public function testInitReadsTheHostsOfDeployPhp(): void
    {
        unlink($this->project . '/.magesync.yml');
        copy(__DIR__ . '/../fixtures/deploy.php', $this->project . '/deploy.php');
        mkdir($this->project . '/bin');
        touch($this->project . '/bin/magento');

        $tester = $this->command('init');
        $this->assertSame(0, $tester->execute([], ['interactive' => false]), $tester->getDisplay());

        $config = (string) file_get_contents($this->project . '/.magesync.yml');
        $this->assertStringContainsString('ssh: app@shop.hypernode.io', $config);
        $this->assertStringContainsString('app_path: ~/shop_production/current', $config);
        $this->assertStringContainsString('port: 2222', $config);
        $this->assertStringContainsString('- magento', $config);
        $this->assertStringContainsString('- nginx', $config);
        $this->assertStringContainsString('- hypernode-incidents', $config);
        $this->assertStringContainsString('Skipped host "dynamic"', $tester->getDisplay(), 'a computed hostname is skipped');
        $this->assertStringNotContainsString('dynamic', $config);

        $trust = $this->command('trust');
        $trust->execute([], ['interactive' => false]);
        $this->assertStringContainsString('already approved', $trust->getDisplay(), 'a config made by init is approved');
    }

    public function testInitOffersAllPresets(): void
    {
        unlink($this->project . '/.magesync.yml');

        $tester = $this->command('init');
        $tester->setInputs(['production', 'app@shop.example', '~/shop/current', '0']);
        $this->assertSame(0, $tester->execute([]), $tester->getDisplay());

        $this->assertStringContainsString('[0] All of the below', $tester->getDisplay());
        $config = (string) file_get_contents($this->project . '/.magesync.yml');
        foreach (['magento', 'magento-reports', 'nginx', 'hypernode-incidents', 'server-nginx'] as $preset) {
            $this->assertStringContainsString('- ' . $preset, $config);
        }
    }

    public function testPruneAsksOrNeedsYes(): void
    {
        $this->trust();
        $this->pull();
        sleep(1);
        $this->pull();

        $prune = $this->command('prune');
        $this->assertSame(1, $prune->execute(['--keep' => '1'], ['interactive' => false]));
        $this->assertCount(2, $this->snapshots());

        $this->assertSame(0, $prune->execute(['--keep' => '1', '--yes' => true], ['interactive' => false]));
        $this->assertCount(1, $this->snapshots());
    }

    public function testSnapshotsAndPruneAskTheHostsInATerminal(): void
    {
        $this->writeConfig(1, ['acceptance' => ['ssh' => 'app@shopacc', 'app_path' => '~/shop/current']]);
        $this->trust();
        foreach (['production', 'acceptance'] as $host) {
            $tester = $this->command('logs');
            $this->assertSame(0, $tester->execute(['host' => $host], ['interactive' => false]), $tester->getDisplay());
        }

        $snapshots = $this->command('snapshots');
        $snapshots->setInputs(['2']);
        $this->assertSame(0, $snapshots->execute([]));
        $this->assertStringContainsString('[0] All hosts', $snapshots->getDisplay());
        $this->assertStringContainsString('[2] acceptance (app@shopacc)', $snapshots->getDisplay());
        $this->assertMatchesRegularExpression('/^\s+acceptance\s+logs/m', $snapshots->getDisplay());
        $this->assertDoesNotMatchRegularExpression('/^\s+production\s+logs/m', $snapshots->getDisplay(), 'only the chosen host');

        $snapshots = $this->command('snapshots');
        $snapshots->setInputs(['']);
        $this->assertSame(0, $snapshots->execute([]));
        $this->assertMatchesRegularExpression('/^\s+production\s+logs/m', $snapshots->getDisplay(), 'Enter for all hosts');
        $this->assertMatchesRegularExpression('/^\s+acceptance\s+logs/m', $snapshots->getDisplay());

        $snapshots = $this->command('snapshots');
        $this->assertSame(0, $snapshots->execute([], ['interactive' => false]));
        $this->assertStringNotContainsString('All hosts', $snapshots->getDisplay(), 'all hosts without asking, without a terminal');

        $prune = $this->command('prune');
        $prune->setInputs(['production', 'yes']);
        $this->assertSame(0, $prune->execute(['--keep' => '0']), $prune->getDisplay());
        $this->assertSame([], glob($this->project . '/magesync/logs/production/2*'));
        $this->assertCount(1, glob($this->project . '/magesync/logs/acceptance/2*'), 'the other host is not touched');
    }

    private function setEnv(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $_SERVER[$name] = $_ENV[$name] = $value;
    }

    private function writeConfig(int $keep, array $extraHosts = []): void
    {
        $hosts = ['production' => ['ssh' => 'app@shop.example', 'app_path' => '~/shop/current']] + $extraHosts;
        $yaml = "hosts:\n";
        foreach ($hosts as $name => $host) {
            $yaml .= sprintf("  %s:\n    ssh: %s\n    app_path: '%s'\n", $name, $host['ssh'], $host['app_path']);
        }
        $yaml .= "logs:\n  presets: [magento, server-nginx]\n  files: [var/log/debug/missing.log]\nkeep: $keep\n";
        file_put_contents($this->project . '/.magesync.yml', $yaml);
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester((new Application(new Services()))->find($name));
    }

    private function trust(): void
    {
        $this->assertSame(0, $this->command('trust')->execute(['--yes' => true], ['interactive' => false]));
    }

    private function pull(array $options = []): void
    {
        $tester = $this->command('logs');
        $this->assertSame(0, $tester->execute(['host' => 'production'] + $options, ['interactive' => false]), $tester->getDisplay());
    }

    /**
     * @return string[] Newest first
     */
    private function snapshots(): array
    {
        $dirs = glob($this->project . '/magesync/logs/production/2*', GLOB_ONLYDIR) ?: [];
        rsort($dirs);

        return $dirs;
    }
}

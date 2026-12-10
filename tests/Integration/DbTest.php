<?php declare(strict_types=1);

namespace Magesync\Tests\Integration;

use Magesync\Application;
use Magesync\Services;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * Dumps a database with a fake gdpr-dump (tests/fixtures/fake-gdpr-dump) on a "server" in a temporary directory.
 * tests/fixtures/fake-ssh stands in for ssh and runs the remote command locally, in $FAKE_REMOTE_HOME.
 */
class DbTest extends TestCase
{
    private const PASSWORD = "it's \"secret\" \\ ü";
    private const GDPR_CONFIG = "extends: magento2\nversion: '2.4.7'\ntables:\n    sales_order:\n        where: 'created_at > date_sub(now(), interval 60 day)'\n";

    private string $base;
    private string $home;
    private string $project;
    private string $previousDir;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/magesync-db-' . uniqid();
        $this->home = $this->base . '/server-home';
        $this->project = $this->base . '/project';

        mkdir($this->home . '/shop/releases/7/app/etc', 0777, true);
        mkdir($this->home . '/bin');
        copy(__DIR__ . '/../fixtures/fake-gdpr-dump', $this->home . '/bin/gdpr-dump');
        $this->writeEnvPhp('db.internal:3307');
        file_put_contents($this->home . '/shop/releases/7/REVISION', "149063c1c0123456789abcdef0123456789abcde\n");
        symlink($this->home . '/shop/releases/7', $this->home . '/shop/current');

        mkdir($this->project);
        file_put_contents($this->project . '/.magesync.yml', "hosts:\n  production:\n    ssh: app@shop.example\n    app_path: '~/shop/current'\ndb:\n  keep: 2\n");
        file_put_contents($this->project . '/gdpr-dump.yaml', self::GDPR_CONFIG);

        mkdir($this->base . '/global');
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

    public function testDumpsWithTheLocalConfigAndTheConnectionOfTheServer(): void
    {
        $this->trust();

        $tester = $this->pull();

        $snapshot = $this->snapshots()[0];
        $dump = (string) gzdecode((string) file_get_contents($snapshot . '/dump.sql.gz'));
        $this->assertMatchesRegularExpression('#^-- file: (/\S+/magesync-[0-9a-f]{16}/gdpr-dump\.yaml) 600 700$#m', $dump, 'private');
        preg_match('#^-- file: (\S+)#m', $dump, $file);
        $this->assertStringContainsString('-- arguments: --no-interaction ' . $file[1], $dump);
        $this->assertFileDoesNotExist($file[1], 'removed after the dump');
        $this->assertDirectoryDoesNotExist(dirname($file[1]));

        preg_match('#^-- as written: (\S+)#m', $dump, $written);
        $this->assertStringNotContainsString('secret', (string) base64_decode($written[1]), 'the connection through the environment');
        $this->assertStringContainsString('%env(MAGESYNC_DB_PASSWORD)%', (string) base64_decode($written[1]));

        $received = Yaml::parse(substr($dump, strpos($dump, 'extends:')));
        $this->assertSame(
            ['name' => 'shop', 'user' => 'app', 'password' => self::PASSWORD, 'host' => 'db.internal', 'port' => '3307'],
            $received['database'],
            'from app/etc/env.php on the server'
        );
        $this->assertSame('created_at > date_sub(now(), interval 60 day)', $received['tables']['sales_order']['where']);

        $this->assertSame(self::GDPR_CONFIG, file_get_contents($snapshot . '/gdpr-dump.yaml'), 'the config that made the dump');
        $manifest = json_decode((string) file_get_contents($snapshot . '/manifest.json'), true);
        $this->assertSame('149063c1c0123456789abcdef0123456789abcde', $manifest['revision']['commit']);
        $this->assertSame(hash('sha256', self::GDPR_CONFIG), $manifest['db']['config_sha256']);
        $this->assertSame(['magento2'], $manifest['db']['templates']);
        $this->assertNull($manifest['db']['config_committed'], 'not a git repository');
        $this->assertStringNotContainsString('secret', (string) file_get_contents($snapshot . '/manifest.json'));
        $this->assertStringNotContainsString('secret', $tester->getDisplay());
        $this->assertStringContainsString('/magesync/', (string) file_get_contents($this->project . '/.gitignore'));
    }

    public function testAsksTheHostInATerminal(): void
    {
        file_put_contents(
            $this->project . '/.magesync.yml',
            "hosts:\n  acceptance:\n    ssh: app@acc.example\n    app_path: /nowhere\n  production:\n    ssh: app@shop.example\n    app_path: '~/shop/current'\n"
        );
        $this->trust();

        $tester = $this->command('db');
        $tester->setInputs(['production']);
        $this->assertSame(0, $tester->execute([]), $tester->getDisplay());

        $this->assertStringContainsString('Host', $tester->getDisplay());
        $this->assertFileExists($this->snapshots()[0] . '/dump.sql.gz');
    }

    public function testPullDbIsADeprecatedAliasOfDb(): void
    {
        $this->trust();

        $tester = $this->command('pull');
        $this->assertSame(0, $tester->execute(['host' => 'production', 'what' => 'db'], ['interactive' => false]), $tester->getDisplay());

        $this->assertStringContainsString('Use: magesync db production', $tester->getDisplay());
        $this->assertFileExists($this->snapshots()[0] . '/dump.sql.gz');

        $refused = $this->command('pull');
        $this->assertSame(1, $refused->execute(['host' => 'production', 'what' => 'db', '--since' => '2d'], ['interactive' => false]));
        $this->assertStringContainsString('--only and --since are for logs only', $refused->getDisplay());
    }

    public function testFollowsAChangeOfTheLocalConfigAfterApproval(): void
    {
        $this->trust();
        $this->pull();
        sleep(1);
        file_put_contents($this->project . '/gdpr-dump.yaml', str_replace('60 day', '120 day', self::GDPR_CONFIG));

        $refused = $this->command('db');
        $this->assertSame(1, $refused->execute(['host' => 'production'], ['interactive' => false]));
        $this->assertStringContainsString('gdpr-dump.yaml is new or changed', (string) preg_replace('/\s+/', ' ', $refused->getDisplay()));
        $this->assertStringContainsString('interval 120 day', $refused->getDisplay(), 'shows the config');

        $asked = $this->command('db');
        $asked->setInputs(['yes']);
        $this->assertSame(0, $asked->execute(['host' => 'production']), $asked->getDisplay());
        $this->assertStringContainsString('Dump the database of production with this config?', $asked->getDisplay());
        $this->assertStringContainsString('interval 120 day', (string) gzdecode((string) file_get_contents($this->snapshots()[0] . '/dump.sql.gz')));

        sleep(1);
        $this->pull();
        $this->assertCount(2, $this->snapshots(), 'db.keep: 2');
    }

    public function testReadsASocketFromEnvPhp(): void
    {
        $this->writeEnvPhp('localhost:/var/run/mysqld/mysqld.sock');
        $this->trust();

        $this->pull();

        $dump = (string) gzdecode((string) file_get_contents($this->snapshots()[0] . '/dump.sql.gz'));
        $received = Yaml::parse(substr($dump, strpos($dump, 'extends:')))['database'];
        $this->assertSame('localhost', $received['host']);
        $this->assertSame('/var/run/mysqld/mysqld.sock', $received['unix_socket']);
        $this->assertArrayNotHasKey('port', $received);
    }

    public function testReportsTheErrorOfGdprDumpAndKeepsNoSnapshot(): void
    {
        file_put_contents($this->project . '/gdpr-dump.yaml', self::GDPR_CONFIG . "fail: true\n");
        $this->trust();

        $tester = $this->command('db');
        $this->assertSame(1, $tester->execute(['host' => 'production'], ['interactive' => false]));

        $this->assertStringContainsString('missing_table', $tester->getDisplay());
        $this->assertSame([], $this->snapshots());
        $this->assertSame([], glob($this->project . '/magesync/db/production/*'), 'no partial snapshot left');
    }

    public function testExplainsAMissingGdprDump(): void
    {
        unlink($this->home . '/bin/gdpr-dump');
        $this->trust();

        $tester = $this->command('db');
        $this->assertSame(1, $tester->execute(['host' => 'production'], ['interactive' => false]));

        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertStringContainsString('gdpr-dump is not installed on production at ~/bin/gdpr-dump', $display);
        $this->assertStringContainsString(
            'mkdir -p ~/bin && curl -fsSL -o ~/bin/gdpr-dump https://github.com/Smile-SA/gdpr-dump/releases/download/5.0.7/gdpr-dump.phar && php ~/bin/gdpr-dump --version',
            $display
        );
    }

    /**
     * @return array<string, array{string, string}> The file at ~/bin/gdpr-dump, and what the error shows of it
     */
    public static function brokenGdprDumps(): array
    {
        return [
            'a page instead of the phar' => ["<html><body>Not Found</body></html>\n", 'Not Found'],
            'a phar that fails' => ["<?php\nfwrite(STDERR, \"gdpr-dump requires PHP 8.1 or newer\\n\");\nexit(1);\n", 'requires PHP 8.1 or newer'],
        ];
    }

    /**
     * @dataProvider brokenGdprDumps
     */
    public function testExplainsAGdprDumpThatDoesNotWork(string $file, string $shown): void
    {
        file_put_contents($this->home . '/bin/gdpr-dump', $file);
        $this->trust();

        $tester = $this->command('db');
        $this->assertSame(1, $tester->execute(['host' => 'production'], ['interactive' => false]));

        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertStringContainsString('gdpr-dump at ~/bin/gdpr-dump on production does not work', $display);
        $this->assertStringContainsString($shown, $display);
        $this->assertMatchesRegularExpression('/with PHP \d+\.\d+/', $display, 'the PHP version of the server');
        $this->assertStringContainsString(
            'mkdir -p ~/bin && curl -fsSL -o ~/bin/gdpr-dump https://github.com/Smile-SA/gdpr-dump/releases/download/5.0.7/gdpr-dump.phar && php ~/bin/gdpr-dump --version',
            $display
        );
        $this->assertSame([], glob($this->project . '/magesync/db/production/*'), 'no partial snapshot left');
    }

    public function testRefusesAConfigThatCannotBeSentSafely(): void
    {
        $this->trust();
        file_put_contents($this->project . '/gdpr-dump.yaml', "extends: magento2\ndump:\n    output: /data/web/public/dump.sql\n");

        $this->expectExceptionMessage('leave out dump.output');

        $this->command('db')->execute(['host' => 'production'], ['interactive' => false]);
    }

    public function testListsAndPrunesTheDumps(): void
    {
        $this->trust();
        $this->pull();

        $snapshots = $this->command('snapshots');
        $snapshots->execute([]);
        $this->assertMatchesRegularExpression('/production\s+db\s+\d{4}-/', $snapshots->getDisplay());

        $prune = $this->command('prune');
        $this->assertSame(0, $prune->execute(['--keep' => '0', '--yes' => true], ['interactive' => false]), $prune->getDisplay());
        $this->assertSame([], $this->snapshots());
    }

    private function writeEnvPhp(string $host): void
    {
        file_put_contents($this->home . '/shop/releases/7/app/etc/env.php', '<?php return ' . var_export(['db' => ['connection' => ['default' => [
            'host' => $host,
            'dbname' => 'shop',
            'username' => 'app',
            'password' => self::PASSWORD,
        ]]]], true) . ';');
    }

    private function setEnv(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $_SERVER[$name] = $_ENV[$name] = $value;
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester((new Application(new Services()))->find($name));
    }

    private function trust(): void
    {
        $tester = $this->command('trust');
        $this->assertSame(0, $tester->execute(['--yes' => true], ['interactive' => false]), $tester->getDisplay());
    }

    private function pull(): CommandTester
    {
        $tester = $this->command('db');
        $this->assertSame(0, $tester->execute(['host' => 'production'], ['interactive' => false]), $tester->getDisplay());

        return $tester;
    }

    /**
     * @return string[] Newest first
     */
    private function snapshots(): array
    {
        $dirs = glob($this->project . '/magesync/db/production/2*', GLOB_ONLYDIR) ?: [];
        rsort($dirs);

        return $dirs;
    }
}

<?php declare(strict_types=1);

namespace Magesync\Tests\Integration;

use Magesync\Application;
use Magesync\Services;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Pulls media with the real rsync from a "server" in a temporary directory, with the shared media directory of a
 * Deployer layout. tests/fixtures/fake-ssh stands in for ssh.
 */
class MediaTest extends TestCase
{
    private string $base;
    private string $home;
    private string $media;
    private string $project;
    private string $previousDir;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/magesync-media-' . uniqid();
        $this->home = $this->base . '/server-home';
        $this->media = $this->home . '/shop/shared/pub/media';
        $this->project = $this->base . '/project';

        // Deployer: pub/media of the release is a symlink to the shared directory
        mkdir($this->home . '/shop/releases/7/pub', 0777, true);
        file_put_contents($this->home . '/shop/releases/7/REVISION', "149063c1c0123456789abcdef0123456789abcde\n");
        symlink($this->home . '/shop/releases/7', $this->home . '/shop/current');
        foreach ([
            'catalog/product/a/b/ab.jpg' => 'product',
            'catalog/product/cache/123/a/b/ab.jpg' => 'resized',
            'wysiwyg/banner.png' => 'banner',
            'wysiwyg/.thumbswysiwyg/banner.png' => 'thumb',
            'customer/a/b/passport.pdf' => 'personal',
            'tmp/catalog/upload.jpg' => 'tmp',
            'export/customers.csv' => 'personal',
            'backup.sql.gz' => 'personal',
            'wysiwyg/video/intro.mp4' => 'large',
        ] as $path => $content) {
            if (!is_dir(dirname($this->media . '/' . $path))) {
                mkdir(dirname($this->media . '/' . $path), 0777, true);
            }
            file_put_contents($this->media . '/' . $path, $content);
        }
        symlink('../../../shared/pub/media', $this->home . '/shop/releases/7/pub/media');

        // The project: a Magento root with git, as on a laptop
        mkdir($this->project . '/bin', 0777, true);
        touch($this->project . '/bin/magento');
        exec('git init -q ' . escapeshellarg($this->project));
        $this->writeConfig('');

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
        foreach (['MAGESYNC_HOME', 'MAGESYNC_SSH', 'FAKE_REMOTE_HOME', 'MAGESYNC_RSYNC'] as $name) {
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    public function testRefusesAConfigThatIsNotApproved(): void
    {
        $tester = $this->command('media');

        $this->assertSame(1, $tester->execute(['host' => 'production'], ['interactive' => false]));
        $this->assertStringContainsString('magesync trust', $tester->getDisplay());
        $this->assertDirectoryDoesNotExist($this->project . '/pub/media');
    }

    public function testPullsTheMediaWithoutCachesAndPersonalDataWithoutConfig(): void
    {
        $this->trust();

        $tester = $this->pull();

        $local = $this->project . '/pub/media';
        $this->assertSame('product', file_get_contents($local . '/catalog/product/a/b/ab.jpg'));
        $this->assertSame('banner', file_get_contents($local . '/wysiwyg/banner.png'));
        $this->assertFileExists($local . '/wysiwyg/video/intro.mp4');
        $this->assertDirectoryDoesNotExist($local . '/catalog/product/cache', 'Magento resizes again');
        $this->assertDirectoryDoesNotExist($local . '/wysiwyg/.thumbswysiwyg');
        $this->assertDirectoryDoesNotExist($local . '/tmp');
        $this->assertDirectoryDoesNotExist($local . '/customer', 'personal data stays on the server');
        $this->assertDirectoryDoesNotExist($local . '/export');
        $this->assertFileDoesNotExist($local . '/backup.sql.gz');

        $display = $tester->getDisplay();
        $this->assertStringContainsString('~/shop/current/pub/media/ → pub/media', $display);
        $this->assertStringContainsString('3 new or changed files', $display);
        $this->assertStringContainsString('/pub/media/', (string) file_get_contents($this->project . '/.gitignore'));

        $state = json_decode((string) file_get_contents($this->project . '/magesync/media/production.json'), true);
        $this->assertSame('ok', $state['status']);
        $this->assertSame(3, $state['transferred_files']);
        $this->assertSame('149063c1c0123456789abcdef0123456789abcde', $state['revision']['commit']);
        $this->assertStringContainsString('/magesync/', (string) file_get_contents($this->project . '/.gitignore'));
    }

    public function testTransfersOnlyWhatChangedAndKeepsLocalFiles(): void
    {
        $this->trust();
        $this->pull();
        mkdir($this->project . '/pub/media/catalog/product/cache', 0777, true);
        file_put_contents($this->project . '/pub/media/catalog/product/cache/local.jpg', 'local cache');
        file_put_contents($this->project . '/pub/media/wysiwyg/local.png', 'uploaded locally');

        sleep(1);
        file_put_contents($this->media . '/wysiwyg/new.png', 'new');
        unlink($this->media . '/wysiwyg/banner.png');

        $tester = $this->pull();
        $this->assertStringContainsString('1 new or changed files', $tester->getDisplay());
        $this->assertFileExists($this->project . '/pub/media/wysiwyg/new.png');
        $this->assertFileExists($this->project . '/pub/media/wysiwyg/banner.png', 'kept without --delete');
        $this->assertFileExists($this->project . '/pub/media/wysiwyg/local.png');

        $this->pull(['--delete' => true]);
        $this->assertFileDoesNotExist($this->project . '/pub/media/wysiwyg/banner.png', 'gone from the server');
        $this->assertFileDoesNotExist($this->project . '/pub/media/wysiwyg/local.png');
        $this->assertFileExists($this->project . '/pub/media/catalog/product/cache/local.jpg', 'excluded files stay');

        $snapshots = $this->command('snapshots');
        $snapshots->execute([], ['interactive' => false]);
        $this->assertMatchesRegularExpression('/production\s+\d{4}-\d\d-\d\d \d\d:\d\d\s+pub\/media\s+149063c1c/', $snapshots->getDisplay());
    }

    public function testFindsTheMagentoRootInASubdirectoryAndUsesTheMediaSection(): void
    {
        unlink($this->project . '/bin/magento');
        mkdir($this->project . '/src/app/etc', 0777, true);
        touch($this->project . '/src/app/etc/env.php');
        $this->writeConfig("media:\n  exclude: ['/wysiwyg/video/']\n");
        $this->trust();

        $this->pull();

        $this->assertFileExists($this->project . '/src/pub/media/wysiwyg/banner.png');
        $this->assertDirectoryDoesNotExist($this->project . '/src/pub/media/wysiwyg/video');
    }

    public function testExplainsAMissingMediaDirectory(): void
    {
        $this->writeConfig("media:\n  path: pub/nothing/\n  target: var/media\n");
        $this->trust();

        $tester = $this->command('media');
        $this->assertSame(1, $tester->execute(['host' => 'production'], ['interactive' => false]));

        $this->assertStringContainsString('~/shop/current/pub/nothing/ does not exist on production', $tester->getDisplay());
        $this->assertFileDoesNotExist($this->project . '/magesync/media/production.json');
    }

    public function testExplainsAProjectWithoutMagentoRoot(): void
    {
        unlink($this->project . '/bin/magento');
        $this->trust();

        $this->expectExceptionMessage('Could not find the Magento root');

        $this->command('media')->execute(['host' => 'production'], ['interactive' => false]);
    }

    public function testRefusesAMediaDirectoryThatLeadsOutsideTheProject(): void
    {
        mkdir($this->base . '/outside');
        file_put_contents($this->base . '/outside/keep.txt', 'not yours to delete');
        mkdir($this->project . '/pub');
        symlink($this->base . '/outside', $this->project . '/pub/media');
        $this->trust();

        try {
            $this->command('media')->execute(['host' => 'production', '--delete' => true], ['interactive' => false]);
            $this->fail('A symlink out of the project must stop the pull');
        } catch (\Magesync\Config\ConfigException $exception) {
            $this->assertStringContainsString('leads outside the project', $exception->getMessage());
        }
        $this->assertSame(['keep.txt'], array_values(array_diff(scandir($this->base . '/outside'), ['.', '..'])));
    }

    public function testDryRunShowsTheCommand(): void
    {
        $this->trust();

        $tester = $this->command('media');
        $this->assertSame(0, $tester->execute(['host' => 'production', '--dry-run' => true], ['interactive' => false]));

        $this->assertStringContainsString("'--exclude=/catalog/product/cache/'", $tester->getDisplay());
        $this->assertStringContainsString("'app@shop.example:shop/current/pub/media/'", $tester->getDisplay());
        $this->assertDirectoryDoesNotExist($this->project . '/pub/media');
    }

    private function setEnv(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $_SERVER[$name] = $_ENV[$name] = $value;
    }

    private function writeConfig(string $extra): void
    {
        file_put_contents(
            $this->project . '/.magesync.yml',
            "hosts:\n  production:\n    ssh: app@shop.example\n    app_path: '~/shop/current'\n" . $extra
        );
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester((new Application(new Services()))->find($name));
    }

    private function trust(): void
    {
        $this->assertSame(0, $this->command('trust')->execute(['--yes' => true], ['interactive' => false]));
    }

    private function pull(array $options = []): CommandTester
    {
        $tester = $this->command('media');
        $this->assertSame(0, $tester->execute(['host' => 'production'] + $options, ['interactive' => false]), $tester->getDisplay());

        return $tester;
    }
}

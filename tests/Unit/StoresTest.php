<?php declare(strict_types=1);

namespace Magesync\Tests\Unit;

use Magesync\Config\GlobalConfig;
use Magesync\Project\Gitignore;
use Magesync\Snapshot\SnapshotStore;
use Magesync\Trust\TrustStore;
use PHPUnit\Framework\TestCase;

class StoresTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/magesync-test-' . uniqid();
        mkdir($this->dir);
    }

    public function testKeepsTheNewestSnapshotsAndRemovesPartialOnes(): void
    {
        $store = new SnapshotStore($this->dir . '/logs/production');
        foreach (['2026-10-20T10-00-00', '2026-10-21T10-00-00', '2026-10-22T10-00-00'] as $name) {
            $partial = $store->startPartial(new \DateTimeImmutable(str_replace('T10-00-00', ' 10:00:00', $name)));
            file_put_contents($partial . '/system.log', 'x');
            $store->finish($partial);
        }
        $interrupted = $store->startPartial(new \DateTimeImmutable('2026-10-23 10:00:00'));

        $this->assertSame('2026-10-22T10-00-00', $store->latest()->name, 'a partial snapshot is not the latest');
        $this->assertSame(['2026-10-20T10-00-00', '2026-10-23T10-00-00.partial'], $store->prune(2));
        $this->assertSame(['2026-10-22T10-00-00', '2026-10-21T10-00-00'], array_map(fn ($s) => $s->name, $store->all()));
        $this->assertDirectoryDoesNotExist($interrupted);
    }

    public function testNeverRemovesOutsideTheStore(): void
    {
        $outside = $this->dir . '/outside';
        mkdir($outside);
        $store = new SnapshotStore($this->dir . '/logs/production');
        mkdir($store->dir(), 0777, true);
        symlink($outside, $store->dir() . '/2026-10-22T10-00-00');

        $store->prune(0);

        $this->assertDirectoryExists($outside);
    }

    public function testLinksOnlyRealFilesInsideThePreviousSnapshot(): void
    {
        $secret = $this->dir . '/secret';
        mkdir($secret);
        file_put_contents($secret . '/id_rsa', 'key');
        $previous = $this->dir . '/previous';
        mkdir($previous . '/logs', 0777, true);
        file_put_contents($previous . '/logs/system.log', 'log');
        symlink($secret, $previous . '/link');
        symlink($secret . '/id_rsa', $previous . '/key.log');

        touch($previous . '/logs/system.log', 1000);
        SnapshotStore::linkFiles($previous, $this->dir . '/new', [
            ['path' => 'logs/system.log', 'size' => 3, 'mtime' => 1000],
            ['path' => 'link/id_rsa', 'size' => 3, 'mtime' => 0],
            ['path' => '../secret/id_rsa', 'size' => 3, 'mtime' => 0],
            ['path' => 'key.log', 'size' => 3, 'mtime' => 0],
            // With the size and time of system.log, so they would match it under their own name
            ['path' => 'logs/../../escaped.log', 'size' => 3, 'mtime' => 1000],
            ['path' => '/tmp/absolute.log', 'size' => 3, 'mtime' => 1000],
        ]);

        $this->assertFileExists($this->dir . '/new/logs/system.log');
        $this->assertSame(fileinode($previous . '/logs/system.log'), fileinode($this->dir . '/new/logs/system.log'));
        $this->assertFileDoesNotExist($this->dir . '/new/link/id_rsa', 'not through a symlinked directory');
        $this->assertFileDoesNotExist($this->dir . '/secret/../new/secret/id_rsa');
        $this->assertFileDoesNotExist($this->dir . '/new/key.log', 'not a symlinked file');
        $this->assertFileDoesNotExist($this->dir . '/escaped.log', 'a name of the server stays inside the snapshot');
        $this->assertFileDoesNotExist($this->dir . '/new/tmp/absolute.log');
    }

    public function testLinksARenamedFileByItsSizeAndTime(): void
    {
        // Hourly rotation: access.log.1.gz became access.log.2.gz, and access.log.2.gz became access.log.3.gz
        $previous = $this->dir . '/previous';
        mkdir($previous);
        file_put_contents($previous . '/access.log.1.gz', 'newer');
        touch($previous . '/access.log.1.gz', 2000);
        file_put_contents($previous . '/access.log.2.gz', 'older!');
        touch($previous . '/access.log.2.gz', 1000);
        file_put_contents($previous . '/system.log', 'line 1');

        SnapshotStore::linkFiles($previous, $this->dir . '/new', [
            ['path' => 'access.log.2.gz', 'size' => 5, 'mtime' => 2000],
            ['path' => 'access.log.3.gz', 'size' => 6, 'mtime' => 1000],
            ['path' => 'system.log', 'size' => 12, 'mtime' => time()],
            ['path' => 'access.log', 'size' => 4, 'mtime' => time()],
        ]);

        $this->assertSame(fileinode($previous . '/access.log.1.gz'), fileinode($this->dir . '/new/access.log.2.gz'), 'same size and time under the new name');
        $this->assertSame(fileinode($previous . '/access.log.2.gz'), fileinode($this->dir . '/new/access.log.3.gz'));
        $this->assertSame(fileinode($previous . '/system.log'), fileinode($this->dir . '/new/system.log'), 'a grown log is the basis for a delta');
        $this->assertFileDoesNotExist($this->dir . '/new/access.log', 'nothing to start from');
        $this->assertFileDoesNotExist($this->dir . '/new/access.log.1.gz', 'only the files of the server');
    }

    public function testLinksByTheSizeAndTimeOnlyALogOfTheSameName(): void
    {
        $previous = $this->dir . '/previous';
        mkdir($previous);
        foreach (['access.log' => 'GET /', 'error.log.1' => 'one', 'error.log.2' => 'two'] as $name => $content) {
            file_put_contents($previous . '/' . $name, $content);
            touch($previous . '/' . $name, 1000);
        }

        SnapshotStore::linkFiles($previous, $this->dir . '/new', [
            ['path' => 'access.log.1', 'size' => 5, 'mtime' => 1000],
            ['path' => 'error.log.3', 'size' => 3, 'mtime' => 1000],
        ]);

        $this->assertFileDoesNotExist($this->dir . '/new/access.log.1', 'another log with the same size and time');
        $this->assertFileDoesNotExist($this->dir . '/new/error.log.3', 'two logs could be it');
    }

    public function testAddsTheDestinationToGitignoreOnce(): void
    {
        file_put_contents($this->dir . '/.gitignore', "/vendor/");

        $this->assertTrue(Gitignore::ensure($this->dir, 'magesync'));
        $this->assertFalse(Gitignore::ensure($this->dir, 'magesync/'));
        $this->assertSame("/vendor/\n# Logs and databases pulled by magesync\n/magesync/\n", file_get_contents($this->dir . '/.gitignore'));
    }

    public function testTrustsAConfigUntilItChanges(): void
    {
        $config = $this->dir . '/.magesync.yml';
        file_put_contents($config, "hosts: {}\n");
        $store = new TrustStore(new GlobalConfig($this->dir . '/global'));

        $this->assertFalse($store->isTrusted($config));
        $store->trust($config);
        $this->assertTrue($store->isTrusted($config));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir . '/global/trusted.json')), -4));

        file_put_contents($config, "hosts: {other: {}}\n");
        $this->assertFalse($store->isTrusted($config), 'a changed config needs approval again');
    }
}

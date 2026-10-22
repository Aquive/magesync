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

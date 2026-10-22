<?php declare(strict_types=1);

namespace Magesync\Tests\Unit;

use Magesync\Config\Host;
use Magesync\Preset\Source;
use Magesync\Remote\Ssh;
use Magesync\Sync\RsyncCommand;
use PHPUnit\Framework\TestCase;

class SourceAndRemoteTest extends TestCase
{
    public function testLandsInTheDirectoryItWasGiven(): void
    {
        $this->assertSame('magento', (new Source('magento', 'var/log/'))->localDir());
        $this->assertSame('php-fpm/php-fpm', (new Source('php-fpm', '/var/log/php-fpm/'))->withDir('php-fpm/php-fpm')->localDir());
    }

    public function testResolvesPathsOnTheServer(): void
    {
        $home = new Host('production', 'app@shop', '~/shop_production/current');
        $absolute = new Host('production', 'app@shop', '/data/web/magento2');

        $this->assertSame('shop_production/current/var/log/', Ssh::remotePath($home, 'var/log/'));
        $this->assertSame('/data/web/magento2/var/log/', Ssh::remotePath($absolute, 'var/log/'));
        $this->assertSame('/var/log/nginx/', Ssh::remotePath($home, '/var/log/nginx/'));
        $this->assertSame('logs/', Ssh::remotePath($home, '~/logs/'));
    }

    public function testShowsTheFullPathOnTheServer(): void
    {
        $home = new Host('production', 'app@shop', '~/shop_production/current');

        $this->assertSame('~/shop_production/current/var/log/', Ssh::displayPath($home, 'var/log/'));
        $this->assertSame('/var/log/nginx/', Ssh::displayPath($home, '/var/log/nginx/'));
        $this->assertSame('/data/web/magento2/var/log/', Ssh::displayPath(new Host('p', 'app@shop', '/data/web/magento2'), 'var/log/'));
    }

    public function testSharesOneSshConnectionPerRun(): void
    {
        $ssh = new Ssh('ssh', '/Users/me/.config/magesync');
        $options = implode(' ', $ssh->options(new Host('production', 'app@shop', '/data', 2222)));

        $this->assertStringContainsString('-p 2222', $options);
        $this->assertStringContainsString('ControlMaster=auto', $options);
        $this->assertStringContainsString('ControlPath=/Users/me/.config/magesync/ssh-%C', $options);
    }

    public function testSkipsConnectionSharingForALongSocketPath(): void
    {
        $ssh = new Ssh('ssh', '/Users/someone/' . str_repeat('very-long-directory/', 4));

        $this->assertStringNotContainsString('ControlMaster', implode(' ', $ssh->options(new Host('p', 'shop', '/data'))));
    }

    public function testBuildsTheRsyncCommand(): void
    {
        $rsync = new RsyncCommand('rsync', new Ssh('ssh', null));
        $host = new Host('production', 'app@shop.hypernode.io', '~/shop/current');

        $this->assertSame(
            ['rsync', '-rltz', '--partial', '-e', 'ssh -o ConnectTimeout=15', '--delete',
                '--include=access.log*', '--include=error.log*', '--exclude=*', 'app@shop.hypernode.io:/var/log/nginx/', '/snapshot/nginx/'],
            $rsync->build($host, new Source('nginx', '/var/log/nginx/', ['access.log*', 'error.log*']), '/snapshot/nginx')
        );

        $this->assertSame(
            ['rsync', '-rltz', '--partial', '-e', 'ssh -o ConnectTimeout=15', '--delete', 'app@shop.hypernode.io:shop/current/var/log/', '/snapshot/magento/'],
            $rsync->build($host, new Source('magento', 'var/log/'), '/snapshot/magento')
        );

        $this->assertSame(
            ['rsync', '-rltz', '--partial', '-e', 'ssh -o ConnectTimeout=15', '--files-from=/tmp/list', 'app@shop.hypernode.io:shop/current/var/log/', '/snapshot/magento/'],
            $rsync->build($host, new Source('magento', 'var/log/'), '/snapshot/magento', '/tmp/list'),
            'with --since: the list of changed files, without --delete'
        );
    }
}

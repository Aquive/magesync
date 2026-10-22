<?php declare(strict_types=1);

namespace Magesync\Tests\Unit;

use Magesync\Config\Host;
use Magesync\Preset\Source;
use Magesync\Remote\Ssh;
use Magesync\Sync\RsyncCommand;
use PHPUnit\Framework\TestCase;

class SourceAndRemoteTest extends TestCase
{
    public function testMirrorsTheServerPathsInASnapshot(): void
    {
        $this->assertSame('app/var/log', (new Source('magento', 'var/log/'))->localDir());
        $this->assertSame('app/var/log', (new Source('files', 'var/log/debug.log'))->localDir());
        $this->assertSame('server/var/log/nginx', (new Source('nginx', '/var/log/nginx/'))->localDir());
        $this->assertSame('server/home/logs', (new Source('files', '~/logs/'))->localDir());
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
            ['rsync', '-rltz', '--partial', '-e', 'ssh -o ConnectTimeout=15', '--link-dest=/project/magesync/logs/production/old/server/var/log/nginx',
                '--include=access.log*', '--include=error.log*', '--exclude=*', 'app@shop.hypernode.io:/var/log/nginx/', '/snapshot/server/var/log/nginx/'],
            $rsync->build(
                $host,
                new Source('hypernode-nginx', '/var/log/nginx/', ['access.log*', 'error.log*']),
                '/snapshot/server/var/log/nginx',
                '/project/magesync/logs/production/old/server/var/log/nginx'
            )
        );

        $this->assertSame(
            ['rsync', '-rltz', '--partial', '-e', 'ssh -o ConnectTimeout=15', 'app@shop.hypernode.io:shop/current/var/log/', '/snapshot/app/var/log/'],
            $rsync->build($host, new Source('magento', 'var/log/'), '/snapshot/app/var/log', null)
        );
    }
}

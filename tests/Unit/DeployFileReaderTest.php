<?php declare(strict_types=1);

namespace Magesync\Tests\Unit;

use Magesync\Deployer\DeployFileReader;
use PHPUnit\Framework\TestCase;

class DeployFileReaderTest extends TestCase
{
    public function testReadsTheHostsWithoutRunningTheFile(): void
    {
        $hosts = (new DeployFileReader())->read(__DIR__ . '/../fixtures/deploy.php');

        $this->assertSame(
            ['hostname' => 'shop.hypernode.io', 'remote_user' => 'app', 'deploy_path' => '~/shop_production', 'port' => null, 'computed' => []],
            $hosts['production']
        );
        $this->assertSame(
            ['hostname' => 'shopacc.hypernode.io', 'remote_user' => 'app', 'deploy_path' => '~/default_path', 'port' => 2222, 'computed' => []],
            $hosts['staging'],
            'setter methods, with the global deploy_path as default'
        );
        $this->assertNull($hosts['dynamic']['hostname'], 'a computed hostname is not read');
        $this->assertSame(['hostname'], $hosts['dynamic']['computed']);
        $this->assertSame(['production', 'staging', 'dynamic'], array_keys($hosts));
    }
}

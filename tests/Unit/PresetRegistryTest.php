<?php declare(strict_types=1);

namespace Magesync\Tests\Unit;

use Magesync\Config\ConfigException;
use Magesync\Config\ConfigLoader;
use Magesync\Config\GlobalConfig;
use Magesync\Preset\PresetRegistry;
use PHPUnit\Framework\TestCase;

class PresetRegistryTest extends TestCase
{
    private string $globalDir;

    protected function setUp(): void
    {
        $this->globalDir = sys_get_temp_dir() . '/magesync-global-' . uniqid();
        mkdir($this->globalDir);
        file_put_contents($this->globalDir . '/config.yml', "presets:\n  php-fpm:\n    - path: /var/log/php-fpm/\n      include: ['*.log*']\n");
    }

    public function testCombinesPresetsAndFiles(): void
    {
        $sources = $this->registry()->sourcesFor($this->config(['magento', 'php-fpm'], ['var/log/debug.log']));

        $this->assertSame(['magento', 'php-fpm', 'files'], array_map(fn ($source) => $source->name, $sources));
        $this->assertSame(['*.log*'], $sources[1]->include);
    }

    public function testGivesEachSourceItsOwnDirectory(): void
    {
        file_put_contents($this->globalDir . '/config.yml', "presets:\n  php:\n    - path: /var/log/php-fpm/\n    - path: /var/log/php/\n");
        $sources = $this->registry()->sourcesFor($this->config(
            ['magento', 'nginx', 'php'],
            ['var/log/debug.log', '/var/log/mysql/slow.log', '~/logs/', 'cron.log']
        ));

        $this->assertSame(
            ['magento-logs', 'nginx-logs', 'php/php-fpm', 'php/php', 'files/var/log', 'files/var/log/mysql', 'files/logs', 'files'],
            array_map(fn ($source) => $source->localDir(), $sources)
        );
    }

    public function testPullsTheHypernodeIncidentsFromTheHomeDirectory(): void
    {
        $sources = $this->registry()->sourcesFor($this->config(['hypernode-incidents'], []));

        $this->assertSame(['~/incidents/'], array_map(fn ($source) => $source->path, $sources));
        $this->assertSame(['hypernode-incidents'], array_map(fn ($source) => $source->localDir(), $sources));
    }

    public function testLimitsToTheChosenSources(): void
    {
        $sources = $this->registry()->sourcesFor($this->config(['magento', 'nginx'], ['var/log/debug.log']), ['files']);

        $this->assertSame(['var/log/debug.log'], array_map(fn ($source) => $source->path, $sources));
    }

    public function testAcceptsTheEarlierNameOfThePreset(): void
    {
        $sources = $this->registry()->sourcesFor($this->config(['hypernode-nginx'], []));

        $this->assertSame(['nginx'], array_map(fn ($source) => $source->name, $sources));
    }

    public function testRejectsAnUnknownPreset(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Unknown preset "laravel"');

        $this->registry()->sourcesFor($this->config(['laravel'], []));
    }

    public function testRejectsAnUnsafeOwnPreset(): void
    {
        file_put_contents($this->globalDir . '/config.yml', "presets:\n  bad:\n    - path: '/var/log; id'\n");

        $this->expectException(ConfigException::class);

        $this->registry()->all();
    }

    private function registry(): PresetRegistry
    {
        return new PresetRegistry(new GlobalConfig($this->globalDir));
    }

    private function config(array $presets, array $files)
    {
        return (new ConfigLoader())->fromArray([
            'hosts' => ['production' => ['ssh' => 'app@shop', 'app_path' => '/data/web/magento2']],
            'logs' => array_filter(['presets' => $presets, 'files' => $files]),
        ], '/project');
    }
}

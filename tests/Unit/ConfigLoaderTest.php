<?php declare(strict_types=1);

namespace Magesync\Tests\Unit;

use Magesync\Config\ConfigException;
use Magesync\Config\ConfigLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfigLoaderTest extends TestCase
{
    private const VALID = [
        'hosts' => ['production' => ['ssh' => 'app@shop.hypernode.io', 'app_path' => '~/shop_production/current']],
        'logs' => ['presets' => ['magento', 'nginx'], 'files' => ['var/log/debug.log']],
    ];

    public function testReadsAValidConfigWithDefaults(): void
    {
        $config = (new ConfigLoader())->fromArray(self::VALID, '/project');

        $this->assertSame('app@shop.hypernode.io', $config->host('production')->ssh);
        $this->assertSame('~/shop_production/current', $config->host('production')->appPath);
        $this->assertSame(['magento', 'nginx'], $config->presets);
        $this->assertSame(['var/log/debug.log'], $config->files);
        $this->assertSame('magesync', $config->dest);
        $this->assertSame(10, $config->keep);
        $this->assertSame('/project/magesync', $config->destDir());
        $this->assertSame('/project/gdpr-dump.yaml', $config->dbConfigFile());
        $this->assertSame('~/bin/gdpr-dump', $config->db->gdprDump);
        $this->assertSame(3, $config->db->keep);
    }

    public function testReadsTheDbSection(): void
    {
        $config = (new ConfigLoader())->fromArray(self::VALID + ['db' => [
            'config' => 'dev/gdpr-dump.yaml',
            'gdpr_dump' => 'vendor/bin/gdpr-dump',
            'keep' => 5,
        ]], '/project');

        $this->assertSame('/project/dev/gdpr-dump.yaml', $config->dbConfigFile());
        $this->assertSame('vendor/bin/gdpr-dump', $config->db->gdprDump);
        $this->assertSame(5, $config->db->keep);
    }

    public function testReadsTheMediaSection(): void
    {
        $defaults = (new ConfigLoader())->fromArray(self::VALID, '/project')->media;
        $this->assertSame('pub/media/', $defaults->path);
        $this->assertNull($defaults->target, 'found in the project');
        $this->assertSame([], $defaults->exclude);

        $media = (new ConfigLoader())->fromArray(self::VALID + ['media' => [
            'path' => '/data/web/media',
            'target' => 'src/pub/media/',
            'exclude' => ['/wysiwyg/video/', '*.mp4', '[Bb]ackup*'],
        ]], '/project')->media;
        $this->assertSame('/data/web/media/', $media->path);
        $this->assertSame('src/pub/media', $media->target);
        $this->assertSame(['/wysiwyg/video/', '*.mp4', '[Bb]ackup*'], $media->exclude);
    }

    public function testFindsTheConfigInAParentDirectory(): void
    {
        $root = sys_get_temp_dir() . '/magesync-find-' . uniqid();
        mkdir($root . '/app/code', 0777, true);
        file_put_contents($root . '/.magesync.yml', "hosts:\n  production:\n    ssh: app@shop.example\n    app_path: /data/web/magento2\n");

        $config = (new ConfigLoader())->loadFrom($root . '/app/code');

        $this->assertSame(realpath($root), $config->rootDir);
        $this->assertSame('/data/web/magento2', $config->host('production')->appPath);
    }

    public static function invalidProvider(): array
    {
        $host = fn (array $override) => ['hosts' => ['production' => $override + ['ssh' => 'app@shop.example', 'app_path' => '/data/web/magento2']]];

        return [
            'no hosts' => [['logs' => ['presets' => ['magento']]], 'hosts must list at least one host'],
            'unknown top key' => [$host([]) + ['post_import' => ['rm -rf /']], 'unknown key "post_import"'],
            'unknown host key' => [$host(['command' => 'id']), 'unknown key "command"'],
            'ssh option injection' => [$host(['ssh' => '-oProxyCommand=id']), 'ssh must be user@host'],
            'ssh with a space' => [$host(['ssh' => 'app@shop.example id']), 'ssh must be user@host'],
            'command in app path' => [$host(['app_path' => '/data; rm -rf ~']), 'app_path must be a path'],
            'command substitution in app path' => [$host(['app_path' => '/data/$(id)']), 'app_path must be a path'],
            'parent directory in app path' => [$host(['app_path' => '/data/../etc']), 'app_path must be a path'],
            'port out of range' => [$host(['port' => 70000]), 'port must be a number'],
            'dest outside the project' => [$host([]) + ['dest' => '../elsewhere'], 'dest must be a directory inside the project'],
            'absolute dest' => [$host([]) + ['dest' => '/tmp/logs'], 'dest must be a directory inside the project'],
            'wildcard in a file' => [$host([]) + ['logs' => ['files' => ['var/log/*.log']]], 'logs.files must be a list of paths'],
            'invalid preset name' => [$host([]) + ['logs' => ['presets' => ['Magento 2']]], 'logs.presets must be a list of preset names'],
            'keep zero' => [$host([]) + ['keep' => 0], 'keep must be a number'],
            'unknown db key' => [$host([]) + ['db' => ['command' => 'id']], 'db: unknown key "command"'],
            'db config outside the project' => [$host([]) + ['db' => ['config' => '../gdpr.yaml']], 'db.config must be a file inside the project'],
            'command in gdpr_dump' => [$host([]) + ['db' => ['gdpr_dump' => '~/bin/gdpr-dump; id']], 'db.gdpr_dump must be the path'],
            'db keep zero' => [$host([]) + ['db' => ['keep' => 0]], 'db.keep must be a number'],
            'unknown media key' => [$host([]) + ['media' => ['delete' => true]], 'media: unknown key "delete"'],
            'media path with a command' => [$host([]) + ['media' => ['path' => 'pub/media; id']], 'media.path must be'],
            'media path the home directory' => [$host([]) + ['media' => ['path' => '~/']], 'media.path must be'],
            'media target outside the project' => [$host([]) + ['media' => ['target' => '../media']], 'media.target must be a directory inside'],
            'media exclude option injection' => [$host([]) + ['media' => ['exclude' => ['--delete-excluded']]], 'media.exclude must be a list'],
            'media exclude with a space' => [$host([]) + ['media' => ['exclude' => ['wysiwyg video']]], 'media.exclude must be a list'],
            'media exclude parent directory' => [$host([]) + ['media' => ['exclude' => ['/../etc/']]], 'media.exclude must be a list'],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testRejectsAnInvalidConfig(array $data, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);

        (new ConfigLoader())->fromArray($data, '/project');
    }

    public function testDoesNotCreateObjectsFromYaml(): void
    {
        $file = sys_get_temp_dir() . '/magesync-yaml-' . uniqid() . '.yml';
        file_put_contents($file, "hosts: !php/object 'O:8:\"stdClass\":0:{}'\n");

        $this->expectException(ConfigException::class);

        (new ConfigLoader())->load($file);
    }

    public function testNamesAnUnknownHost(): void
    {
        $this->expectExceptionMessage('Unknown host "acceptance". Hosts in .magesync.yml: production');

        (new ConfigLoader())->fromArray(self::VALID, '/project')->host('acceptance');
    }
}

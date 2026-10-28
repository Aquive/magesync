<?php declare(strict_types=1);

namespace Magesync\Tests\Unit;

use Magesync\Config\ConfigException;
use Magesync\Db\GdprDumpConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class GdprDumpConfigTest extends TestCase
{
    public function testAcceptsTheExample(): void
    {
        $config = GdprDumpConfig::fromYaml(GdprDumpConfig::EXAMPLE, 'gdpr-dump.yaml');

        $this->assertSame(['magento2'], $config->templates());
        $this->assertSame(GdprDumpConfig::EXAMPLE, $config->yaml, 'sent as it is');
    }

    public function testAddsTheDatabaseAsAKeyOfTheConfig(): void
    {
        $database = ['name' => 'shop', 'user' => 'app', 'password' => "it's \"secret\" \\ ü", 'host' => 'db', 'port' => '3307'];

        $yaml = GdprDumpConfig::withDatabase("extends: magento2\ntables:\n    quote:\n        truncate: true", $database);

        $this->assertSame(
            ['extends' => 'magento2', 'tables' => ['quote' => ['truncate' => true]], 'database' => $database],
            Yaml::parse($yaml)
        );
    }

    public static function invalidProvider(): array
    {
        return [
            'database' => ["database:\n    host: db\n", 'leave out database'],
            'output to a file on the server' => ["dump:\n    output: /data/web/public/dump.sql\n", 'leave out dump.output'],
            'compress' => ["dump:\n    compress: gzip\n", 'leave out dump.compress'],
            'extends a file' => ["extends: ../other.yaml\n", 'extends can only name built-in templates'],
            'extends a list with a file' => ["extends: [magento2, /etc/passwd]\n", 'extends can only name built-in templates'],
            'a list' => ["- magento2\n", 'must be a mapping'],
            'flow style' => ["{extends: magento2}\n", 'block style'],
            'document end' => ["extends: magento2\n...\n", 'block style'],
            'php object' => ["tables: !php/object 'O:8:\"stdClass\":0:{}'\n", 'is not valid'],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testRejectsAConfigMagesyncCannotSendSafely(string $yaml, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);

        GdprDumpConfig::fromYaml($yaml, 'gdpr-dump.yaml');
    }

    public function testShowsAnExampleWhenTheConfigIsMissing(): void
    {
        $this->expectExceptionMessage("extends: 'magento2'");

        GdprDumpConfig::load(sys_get_temp_dir() . '/magesync-none-' . uniqid() . '.yaml');
    }
}

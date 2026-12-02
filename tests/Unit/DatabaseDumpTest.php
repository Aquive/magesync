<?php declare(strict_types=1);

namespace Magesync\Tests\Unit;

use Magesync\Config\Host;
use Magesync\Db\DatabaseDump;
use PHPUnit\Framework\TestCase;

class DatabaseDumpTest extends TestCase
{
    private const URL = 'https://github.com/Smile-SA/gdpr-dump/releases/download/5.0.7/gdpr-dump.phar';

    public function testInstallsGdprDumpInTheHomeDirectory(): void
    {
        $this->assertSame(
            'mkdir -p ~/bin && curl -fsSL -o ~/bin/gdpr-dump ' . self::URL . ' && php ~/bin/gdpr-dump --version',
            DatabaseDump::installCommand(new Host('production', 'app@shop', '~/shop/current'), '~/bin/gdpr-dump')
        );
    }

    public function testInstallsGdprDumpRelativeToTheApplication(): void
    {
        $this->assertSame(
            'mkdir -p /data/web/magento2/tools && curl -fsSL -o /data/web/magento2/tools/gdpr-dump ' . self::URL
            . ' && php /data/web/magento2/tools/gdpr-dump --version',
            DatabaseDump::installCommand(new Host('production', 'app@shop', '/data/web/magento2'), 'tools/gdpr-dump')
        );
    }

    public function testQuotesAPathWithSpecialCharacters(): void
    {
        $this->assertSame(
            "mkdir -p ~/'my tools' && curl -fsSL -o ~/'my tools/gdpr dump' " . self::URL . " && php ~/'my tools/gdpr dump' --version",
            DatabaseDump::installCommand(new Host('production', 'app@shop', '~/shop/current'), '~/my tools/gdpr dump')
        );
    }
}

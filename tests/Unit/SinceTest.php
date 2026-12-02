<?php declare(strict_types=1);

namespace Magesync\Tests\Unit;

use InvalidArgumentException;
use Magesync\Config\Host;
use Magesync\Preset\Source;
use Magesync\Remote\Ssh;
use Magesync\Sync\RemoteFiles;
use Magesync\Sync\Since;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SinceTest extends TestCase
{
    public static function periodProvider(): array
    {
        return [
            '30 minutes' => ['30m', 30],
            '12 hours' => ['12h', 720],
            '2 days' => ['2d', 2880],
            '1 week' => ['1w', 10080],
            'a date' => ['2026-10-21', 2160],
            'a date and time' => ['2026-10-21 18:30', 1050],
        ];
    }

    #[DataProvider('periodProvider')]
    public function testReadsAPeriodOrADate(string $value, int $minutes): void
    {
        $since = Since::parse($value, new \DateTimeImmutable('2026-10-22 12:00:00'));

        $this->assertSame($minutes, $since->minutes());
    }

    public static function invalidProvider(): array
    {
        return [['yesterday'], ['2d; rm -rf /'], ['10y'], ['2026-10-23'], ['']];
    }

    #[DataProvider('invalidProvider')]
    public function testRejectsAnythingElse(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        Since::parse($value, new \DateTimeImmutable('2026-10-22 12:00:00'));
    }

    private const STAT = "-exec perl -le 'for (@ARGV) { my @s = lstat or next; print \"\$s[7] \$s[9] \$_\" }' {} +";

    public function testListsTheFilesWithFind(): void
    {
        $since = Since::parse('2h', new \DateTimeImmutable('2026-10-22 12:00:00'));
        $host = new Host('production', 'app@shop', '~/shop/current');
        $remoteFiles = new RemoteFiles(new Ssh('ssh', null));

        $this->assertSame(
            "cd 'shop/current/var/log' 2>/dev/null || exit 3; find . -type f -mmin -120 " . self::STAT,
            $remoteFiles->script($host, new Source('magento', 'var/log/'), $since)
        );
        $this->assertSame(
            "cd '/var/log/nginx' 2>/dev/null || exit 3; find . -maxdepth 1 -type f -mmin -120 \\( -name 'access.log*' -o -name 'error.log*' \\) " . self::STAT,
            $remoteFiles->script($host, new Source('nginx', '/var/log/nginx/', ['access.log*', 'error.log*']), $since)
        );
        $this->assertSame(
            "cd 'shop/current/var/log' 2>/dev/null || exit 3; find . -maxdepth 1 -type f -mmin -120 \\( -name 'debug.log' \\) " . self::STAT,
            $remoteFiles->script($host, new Source('files', 'var/log/debug.log'), $since)
        );
        $this->assertSame(
            "cd 'shop/current/var/log' 2>/dev/null || exit 3; find . -type f " . self::STAT,
            $remoteFiles->script($host, new Source('magento', 'var/log/'), null),
            'all files without a moment'
        );
    }
}

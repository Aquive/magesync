<?php declare(strict_types=1);

namespace Magesync\Sync;

use InvalidArgumentException;

/**
 * A moment to pull files from: a period back from now ("30m", "12h", "2d", "1w") or a local date and time
 * ("2026-10-20", "2026-10-20 14:00"). Files changed before it are skipped.
 */
final class Since
{
    private const UNITS = ['m' => 1, 'h' => 60, 'd' => 1440, 'w' => 10080];

    private function __construct(
        public readonly string $value,
        public readonly \DateTimeImmutable $from,
        private readonly \DateTimeImmutable $now
    ) {
    }

    public static function parse(string $value, ?\DateTimeImmutable $now = null): self
    {
        $now ??= new \DateTimeImmutable();
        $value = trim($value);

        if (preg_match('/^(\d{1,6})([mhdw])$/', $value, $match)) {
            $from = $now->modify(sprintf('-%d minutes', (int) $match[1] * self::UNITS[$match[2]]));
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}( \d{1,2}:\d{2}(:\d{2})?)?$/', $value)) {
            $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $value)
                ?: new \DateTimeImmutable($value);
        } else {
            throw new InvalidArgumentException(sprintf(
                '"%s" is not a period or date. Use for example 30m, 12h, 2d, 1w, 2026-10-20 or "2026-10-20 14:00".',
                $value
            ));
        }

        if ($from >= $now) {
            throw new InvalidArgumentException(sprintf('"%s" is not in the past.', $value));
        }

        return new self($value, $from, $now);
    }

    /**
     * For find -mmin: whole minutes back from now, rounded up so no file of the period is missed. Minutes instead of a
     * date, so the time zone of the server does not matter.
     */
    public function minutes(): int
    {
        return max(1, (int) ceil(($this->now->getTimestamp() - $this->from->getTimestamp()) / 60));
    }
}

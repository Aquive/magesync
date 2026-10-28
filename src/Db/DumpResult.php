<?php declare(strict_types=1);

namespace Magesync\Db;

final class DumpResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $error,
        public readonly int $size
    ) {
    }

    public function isSuccessful(): bool
    {
        return $this->exitCode === 0;
    }
}

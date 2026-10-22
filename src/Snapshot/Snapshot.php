<?php declare(strict_types=1);

namespace Magesync\Snapshot;

final class Snapshot
{
    public function __construct(
        public readonly string $name,
        public readonly string $dir,
        public readonly ?array $manifest
    ) {
    }

    public function commit(): ?string
    {
        return $this->manifest['revision']['commit'] ?? null;
    }

    public function commitSubject(): ?string
    {
        return $this->manifest['revision']['subject'] ?? null;
    }

    public function since(): ?string
    {
        return $this->manifest['since']['value'] ?? null;
    }

    public function totalSize(): int
    {
        return (int) ($this->manifest['total_size'] ?? 0);
    }

    public function hasErrors(): bool
    {
        foreach ($this->manifest['sources'] ?? [] as $source) {
            if (($source['status'] ?? 'ok') !== 'ok') {
                return true;
            }
        }

        return false;
    }
}

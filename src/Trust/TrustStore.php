<?php declare(strict_types=1);

namespace Magesync\Trust;

use Magesync\Config\GlobalConfig;

/**
 * Remembers which project configs the user approved, like direnv: a cloned or changed .magesync.yml can point to
 * another server, so it is only used after the user has seen and approved its hosts.
 */
final class TrustStore
{
    public function __construct(private readonly GlobalConfig $globalConfig)
    {
    }

    public function isTrusted(string $configFile): bool
    {
        $trusted = $this->read();

        return ($trusted[$this->key($configFile)] ?? null) === $this->hash($configFile);
    }

    public function trust(string $configFile): void
    {
        $trusted = $this->read();
        $trusted[$this->key($configFile)] = $this->hash($configFile);

        $file = $this->file();
        $this->globalConfig->ensureDir();
        file_put_contents($file, json_encode($trusted, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
        chmod($file, 0600);
    }

    private function read(): array
    {
        $file = $this->file();
        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    private function file(): string
    {
        return $this->globalConfig->dir() . '/trusted.json';
    }

    private function key(string $configFile): string
    {
        return realpath($configFile) ?: $configFile;
    }

    private function hash(string $configFile): string
    {
        return hash_file('sha256', $configFile) ?: '';
    }
}

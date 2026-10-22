<?php declare(strict_types=1);

namespace Magesync\Config;

/**
 * A server to pull from: an ssh destination (user@host or an alias from ~/.ssh/config) and the application root on it.
 */
final class Host
{
    public function __construct(
        public readonly string $name,
        public readonly string $ssh,
        public readonly string $appPath,
        public readonly ?int $port = null
    ) {
    }
}

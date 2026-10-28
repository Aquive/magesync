<?php declare(strict_types=1);

namespace Magesync\Config;

/**
 * The db section of .magesync.yml: the gdpr-dump config in the project, which is sent along with every dump, and
 * gdpr-dump on the server.
 */
final class DbConfig
{
    public const DEFAULT_CONFIG = 'gdpr-dump.yaml';
    public const DEFAULT_GDPR_DUMP = '~/bin/gdpr-dump';
    public const DEFAULT_KEEP = 3;

    public function __construct(
        public readonly string $config = self::DEFAULT_CONFIG,
        public readonly string $gdprDump = self::DEFAULT_GDPR_DUMP,
        public readonly int $keep = self::DEFAULT_KEEP
    ) {
    }
}

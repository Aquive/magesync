<?php declare(strict_types=1);

namespace Magesync\Config;

final class ProjectConfig
{
    public const FILE_NAME = '.magesync.yml';
    public const DEFAULT_DEST = 'magesync';
    public const DEFAULT_KEEP = 10;

    /**
     * @param array<string, Host> $hosts
     * @param string[] $presets
     * @param string[] $files Extra files or directories, relative to the application root or absolute
     */
    public function __construct(
        public readonly string $rootDir,
        public readonly array $hosts,
        public readonly array $presets,
        public readonly array $files,
        public readonly string $dest = self::DEFAULT_DEST,
        public readonly int $keep = self::DEFAULT_KEEP,
        public readonly DbConfig $db = new DbConfig(),
        public readonly MediaConfig $media = new MediaConfig()
    ) {
    }

    public function file(): string
    {
        return $this->rootDir . '/' . self::FILE_NAME;
    }

    public function host(string $name): Host
    {
        if (!isset($this->hosts[$name])) {
            throw new ConfigException(sprintf(
                'Unknown host "%s". Hosts in %s: %s',
                $name,
                self::FILE_NAME,
                implode(', ', array_keys($this->hosts))
            ));
        }

        return $this->hosts[$name];
    }

    /**
     * The gdpr-dump config of the project.
     */
    public function dbConfigFile(): string
    {
        return $this->rootDir . '/' . $this->db->config;
    }

    public function destDir(): string
    {
        return $this->rootDir . '/' . $this->dest;
    }
}

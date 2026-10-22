<?php declare(strict_types=1);

namespace Magesync\Preset;

/**
 * Something to pull: a directory (ending with "/") or a file on the server. A relative path is relative to the
 * application root, an absolute path is a server path. Include patterns limit a directory to matching file names.
 */
final class Source
{
    /**
     * @param string[] $include
     */
    public function __construct(
        public readonly string $name,
        public readonly string $path,
        public readonly array $include = []
    ) {
    }

    public function isDirectory(): bool
    {
        return str_ends_with($this->path, '/');
    }

    public function isServerPath(): bool
    {
        return str_starts_with($this->path, '/') || str_starts_with($this->path, '~/');
    }

    /**
     * Where the source lands in a snapshot: app/<path> for the application, server/<path> for server paths, so a
     * snapshot mirrors the paths on the server.
     */
    public function localDir(): string
    {
        $path = $this->isServerPath() ? 'server/' . ltrim(preg_replace('#^~/#', 'home/', $this->path), '/') : 'app/' . $this->path;

        return rtrim($this->isDirectory() ? $path : dirname($path), '/');
    }
}

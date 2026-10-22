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
     * @param string|null $dir The directory in a snapshot, see localDir()
     */
    public function __construct(
        public readonly string $name,
        public readonly string $path,
        public readonly array $include = [],
        private readonly ?string $dir = null
    ) {
    }

    public function withDir(string $dir): self
    {
        return new self($this->name, $this->path, $this->include, $dir);
    }

    /**
     * Where the source lands in a snapshot: the directory the preset registry gave it, such as "magento" or "nginx",
     * or else the name of the source.
     */
    public function localDir(): string
    {
        return $this->dir ?? $this->name;
    }
}

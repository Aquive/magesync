<?php declare(strict_types=1);

namespace Magesync\Sync;

use Magesync\Config\Host;
use Magesync\Preset\Source;
use Magesync\Remote\Ssh;

/**
 * The rsync command for one source. Only options that both rsync and the openrsync of macOS know are used.
 * With --link-dest, a file that did not change since the previous snapshot becomes a hard link to it, and a log that
 * grew is transferred as a delta: a snapshot costs only what changed.
 */
final class RsyncCommand
{
    public function __construct(
        private readonly string $rsyncBinary,
        private readonly Ssh $ssh
    ) {
    }

    public static function fromEnvironment(Ssh $ssh): self
    {
        return new self(getenv('MAGESYNC_RSYNC') ?: 'rsync', $ssh);
    }

    /**
     * @param string|null $filesFrom A local file with the paths to pull, relative to baseDir() (see ChangedFiles)
     * @return string[]
     */
    public function build(Host $host, Source $source, string $targetDir, ?string $linkDest, ?string $filesFrom = null): array
    {
        $command = [$this->rsyncBinary, '-rltz', '--partial', '-e', $this->ssh->rsyncShell($host)];

        if ($linkDest !== null) {
            $command[] = '--link-dest=' . $linkDest;
        }

        if ($filesFrom !== null) {
            // The list is already filtered, and names the files relative to the base directory
            $command[] = '--files-from=' . $filesFrom;
            $command[] = $host->ssh . ':' . self::baseDir($host, $source) . '/';
        } else {
            foreach ($source->include as $pattern) {
                $command[] = '--include=' . $pattern;
            }
            if ($source->include !== []) {
                $command[] = '--exclude=*';
            }
            $command[] = $host->ssh . ':' . Ssh::remotePath($host, $source->path);
        }

        $command[] = rtrim($targetDir, '/') . '/';

        return $command;
    }

    /**
     * The directory on the server a source is pulled from: the source itself, or the directory of a file.
     */
    public static function baseDir(Host $host, Source $source): string
    {
        $path = Ssh::remotePath($host, $source->path);

        return str_ends_with($path, '/') ? rtrim($path, '/') : dirname($path);
    }
}

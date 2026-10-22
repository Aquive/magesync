<?php declare(strict_types=1);

namespace Magesync\Sync;

use Magesync\Config\Host;
use Magesync\Preset\Source;
use Magesync\Remote\Ssh;

/**
 * The rsync command for one source. Only options that both rsync and the openrsync of macOS know are used.
 *
 * The target directory already holds hard links to the files of the previous snapshot (SnapshotStore::linkFiles()).
 * rsync leaves an unchanged file as it is, transfers only the new part of a grown log, and with --delete removes what
 * is gone from the server. --link-dest would be simpler, but the openrsync of macOS does not use it as the basis for a
 * delta, so every grown log would be transferred in full.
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
    public function build(Host $host, Source $source, string $targetDir, ?string $filesFrom = null): array
    {
        $command = [$this->rsyncBinary, '-rltz', '--partial', '-e', $this->ssh->rsyncShell($host)];

        if ($filesFrom === null) {
            // The snapshot mirrors the server: a log that is gone there is not kept from the previous snapshot
            $command[] = '--delete';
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

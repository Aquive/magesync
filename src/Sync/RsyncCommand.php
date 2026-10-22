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
     * @return string[]
     */
    public function build(Host $host, Source $source, string $targetDir, ?string $linkDest): array
    {
        $command = [$this->rsyncBinary, '-rltz', '--partial', '-e', $this->ssh->rsyncShell($host)];

        if ($linkDest !== null) {
            $command[] = '--link-dest=' . $linkDest;
        }

        if ($source->include !== []) {
            foreach ($source->include as $pattern) {
                $command[] = '--include=' . $pattern;
            }
            $command[] = '--exclude=*';
        }

        $command[] = $host->ssh . ':' . Ssh::remotePath($host, $source->path);
        $command[] = rtrim($targetDir, '/') . '/';

        return $command;
    }
}

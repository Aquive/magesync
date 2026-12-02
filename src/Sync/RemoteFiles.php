<?php declare(strict_types=1);

namespace Magesync\Sync;

use Magesync\Config\Host;
use Magesync\Preset\Source;
use Magesync\Remote\Ssh;
use RuntimeException;

/**
 * Lists the files of a source on the server with their size and time, all of them or those changed since a moment,
 * with find. rsync has no filter on time, so a list of changed files is passed to rsync with --files-from. The size
 * and time find a log that rotation renamed in the previous snapshot (SnapshotStore::linkFiles()).
 */
final class RemoteFiles
{
    public const MISSING = 3;

    /** find has no portable way to print the size and time (-printf is GNU only), perl's stat has */
    private const STAT = 'for (@ARGV) { my @s = lstat or next; print "$s[7] $s[9] $_" }';

    public function __construct(private readonly Ssh $ssh)
    {
    }

    /**
     * @return array<int, array{path: string, size: int, mtime: int}> Paths relative to RsyncCommand::baseDir()
     * @throws MissingSourceException When the source does not exist on the host
     */
    public function list(Host $host, Source $source, ?Since $since): array
    {
        $process = $this->ssh->run($host, $this->script($host, $source, $since), 300);

        if ($process->getExitCode() === self::MISSING) {
            throw new MissingSourceException(sprintf('%s does not exist', Ssh::displayPath($host, $source->path)));
        }
        if (!$process->isSuccessful()) {
            throw new RuntimeException(trim($process->getErrorOutput()) ?: 'find failed');
        }

        $files = [];
        foreach (explode("\n", $process->getOutput()) as $line) {
            if (preg_match('#^(\d+) (\d+) \./(.+)$#', $line, $match) === 1) {
                $files[] = ['path' => $match[3], 'size' => (int) $match[1], 'mtime' => (int) $match[2]];
            }
        }
        usort($files, fn ($a, $b) => strcmp($a['path'], $b['path']));

        return $files;
    }

    public function script(Host $host, Source $source, ?Since $since): string
    {
        $isDirectory = str_ends_with($source->path, '/');
        $names = $isDirectory ? $source->include : [basename($source->path)];

        $find = ['find', '.'];
        if (!$isDirectory || $source->include !== []) {
            // rsync takes include patterns at the top level only, find does the same
            array_push($find, '-maxdepth', '1');
        }
        array_push($find, '-type', 'f');
        if ($since !== null) {
            array_push($find, '-mmin', '-' . $since->minutes());
        }
        if ($names !== []) {
            $tests = [];
            foreach ($names as $name) {
                $tests[] = '-name ' . escapeshellarg($name);
            }
            $find[] = '\\( ' . implode(' -o ', $tests) . ' \\)';
        }
        // -exec instead of a pipe, so an error of find is not lost
        array_push($find, '-exec', 'perl', '-le', escapeshellarg(self::STAT), '{}', '+');

        return sprintf(
            'cd %s 2>/dev/null || exit %d; %s',
            escapeshellarg(RsyncCommand::baseDir($host, $source)),
            self::MISSING,
            implode(' ', $find)
        );
    }
}

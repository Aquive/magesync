<?php declare(strict_types=1);

namespace Magesync\Sync;

use Magesync\Config\Host;
use Magesync\Preset\Source;
use Magesync\Remote\Ssh;
use RuntimeException;

/**
 * Lists the files of a source that changed since a moment, with find on the server. rsync has no filter on time, so
 * the list is passed to rsync with --files-from.
 */
final class ChangedFiles
{
    public const MISSING = 3;

    public function __construct(private readonly Ssh $ssh)
    {
    }

    /**
     * @return string[] Paths relative to RsyncCommand::baseDir()
     * @throws MissingSourceException When the source does not exist on the host
     */
    public function list(Host $host, Source $source, Since $since): array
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
            if (str_starts_with($line, './') && strlen($line) > 2) {
                $files[] = substr($line, 2);
            }
        }
        sort($files);

        return $files;
    }

    public function script(Host $host, Source $source, Since $since): string
    {
        $isDirectory = str_ends_with($source->path, '/');
        $names = $isDirectory ? $source->include : [basename($source->path)];

        $find = ['find', '.'];
        if (!$isDirectory || $source->include !== []) {
            // rsync takes include patterns at the top level only, find does the same
            array_push($find, '-maxdepth', '1');
        }
        array_push($find, '-type', 'f', '-mmin', '-' . $since->minutes());
        if ($names !== []) {
            $tests = [];
            foreach ($names as $name) {
                $tests[] = '-name ' . escapeshellarg($name);
            }
            $find[] = '\\( ' . implode(' -o ', $tests) . ' \\)';
        }
        $find[] = '-print';

        return sprintf(
            'cd %s 2>/dev/null || exit %d; %s',
            escapeshellarg(RsyncCommand::baseDir($host, $source)),
            self::MISSING,
            implode(' ', $find)
        );
    }
}

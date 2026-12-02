<?php declare(strict_types=1);

namespace Magesync\Snapshot;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The snapshots of one host: <dest>/<kind>/<host>/<timestamp>. A pull writes to <timestamp>.partial and renames it
 * when done, so an interrupted pull never looks like a complete snapshot.
 */
final class SnapshotStore
{
    public const MANIFEST = 'manifest.json';
    private const PARTIAL = '.partial';
    private const NAME = '/^\d{4}-\d{2}-\d{2}T\d{2}-\d{2}-\d{2}$/';

    public function __construct(private readonly string $dir)
    {
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function startPartial(\DateTimeImmutable $time): string
    {
        $name = $time->format('Y-m-d\TH-i-s');
        $partial = $this->dir . '/' . $name . self::PARTIAL;

        if (is_dir($this->dir . '/' . $name) || is_dir($partial)) {
            throw new \RuntimeException(sprintf('Snapshot %s already exists, try again in a second', $name));
        }

        mkdir($partial, 0700, true);

        return $partial;
    }

    public function finish(string $partial): string
    {
        $final = substr($partial, 0, -strlen(self::PARTIAL));
        rename($partial, $final);

        return $final;
    }

    public function discard(string $partial): void
    {
        $this->remove($partial);
    }

    /**
     * Complete snapshots, newest first.
     *
     * @return Snapshot[]
     */
    public function all(): array
    {
        if (!is_dir($this->dir)) {
            return [];
        }

        $names = array_filter(scandir($this->dir) ?: [], fn ($name) => preg_match(self::NAME, $name) === 1
            && is_dir($this->dir . '/' . $name));
        rsort($names);

        return array_map(function (string $name) {
            $dir = $this->dir . '/' . $name;
            $manifest = is_file($dir . '/' . self::MANIFEST)
                ? json_decode((string) file_get_contents($dir . '/' . self::MANIFEST), true)
                : null;

            return new Snapshot($name, $dir, is_array($manifest) ? $manifest : null);
        }, array_values($names));
    }

    public function latest(): ?Snapshot
    {
        return $this->all()[0] ?? null;
    }

    /**
     * The snapshots that prune($keep) removes: all but the newest $keep, and partial snapshots of interrupted pulls.
     *
     * @return array<string, string> Name => directory
     */
    public function prunable(int $keep): array
    {
        $result = [];

        foreach (array_slice($this->all(), $keep) as $snapshot) {
            $result[$snapshot->name] = $snapshot->dir;
        }
        foreach (glob($this->dir . '/*' . self::PARTIAL, GLOB_ONLYDIR) ?: [] as $partial) {
            $result[basename($partial)] = $partial;
        }

        return $result;
    }

    /**
     * @return string[] The names of the removed snapshots
     */
    public function prune(int $keep): array
    {
        $prunable = $this->prunable($keep);
        foreach ($prunable as $dir) {
            $this->remove($dir);
        }

        return array_keys($prunable);
    }

    /**
     * Fills $to with hard links to files of $from, for the files of the server in $remote. rsync then uses them as the
     * basis for a delta: a grown log costs only its new part. rsync writes a changed file to a new file and renames it,
     * so the file in $from never changes. Falls back to a copy on another filesystem.
     *
     * A file of $from with the same size and time as the file of the server is linked under the name it has on the
     * server, so rsync skips it: rotation renames a log (access.log.2.gz becomes access.log.3.gz) without changing it.
     * It has to be in the same directory with the same name apart from numbers, and be the only such file, as rsync
     * would take it for the file of the server. Otherwise the file with the same name is linked, which may have grown.
     *
     * @param array<int, array{path: string, size: int, mtime: int}> $remote Paths relative to $from
     */
    public static function linkFiles(string $from, string $to, array $remote): void
    {
        // Only real files inside $from: the paths come from the server, and the previous snapshot can hold symlinks
        // made by rsync, so a path is never trusted to stay inside $from on its own
        $base = realpath($from);
        if ($base === false) {
            return;
        }
        $byPath = [];
        $bySizeAndTime = [];
        foreach (self::files($base) as $file) {
            $source = $base . '/' . $file['path'];
            if (is_link($source) || realpath($source) !== $source) {
                continue;
            }
            $byPath[$file['path']] = $file;
            $bySizeAndTime[self::rotationKey($file)][] = $file;
        }

        foreach ($remote as $file) {
            // The name comes from the server: it stays inside $to
            if (!self::isSafePath($file['path'])) {
                continue;
            }
            $same = $byPath[$file['path']] ?? null;
            $match = $same !== null && $same['size'] === $file['size'] && $same['mtime'] === $file['mtime']
                ? $same
                : self::only($bySizeAndTime[self::rotationKey($file)] ?? []) ?? $same;
            if ($match === null) {
                continue;
            }

            $real = $base . '/' . $match['path'];
            $target = $to . '/' . $file['path'];
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0700, true);
            }
            if (!@link($real, $target)) {
                copy($real, $target);
                touch($target, (int) filemtime($real));
            }
        }
    }

    /**
     * The same for a log before and after rotation renamed it: its directory, its name without numbers, size and time.
     *
     * @param array{path: string, size: int, mtime: int} $file
     */
    private static function rotationKey(array $file): string
    {
        return implode("\0", [
            dirname($file['path']),
            preg_replace('/\d+/', '#', basename($file['path'])),
            $file['size'],
            $file['mtime'],
        ]);
    }

    /**
     * @template T
     * @param T[] $candidates
     * @return T|null
     */
    private static function only(array $candidates): mixed
    {
        return count($candidates) === 1 ? $candidates[0] : null;
    }

    private static function isSafePath(string $path): bool
    {
        return $path !== '' && !str_starts_with($path, '/') && !in_array('..', explode('/', $path), true);
    }

    /**
     * @return array<int, array{path: string, size: int, mtime: int}>
     */
    public static function files(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getFilename() !== self::MANIFEST) {
                $files[] = [
                    'path' => substr($file->getPathname(), strlen(rtrim($dir, '/')) + 1),
                    'size' => $file->getSize(),
                    'mtime' => $file->getMTime(),
                ];
            }
        }
        usort($files, fn ($a, $b) => strcmp($a['path'], $b['path']));

        return $files;
    }

    /**
     * Empties a directory of the snapshot being made, such as a source that turned out to be missing on the server.
     */
    public function clear(string $dir): void
    {
        if (is_dir($dir)) {
            $this->remove($dir);
        }
        mkdir($dir, 0700, true);
    }

    private function remove(string $dir): void
    {
        // Only ever remove inside this store
        $real = realpath($dir);
        $base = realpath($this->dir);
        if ($real === false || $base === false || !str_starts_with($real, $base . '/')) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($real);
    }
}

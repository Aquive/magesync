<?php declare(strict_types=1);

namespace Magesync\Project;

use Symfony\Component\Process\Process;

/**
 * Pulled logs and databases hold personal data and never belong in git.
 */
final class Gitignore
{
    /**
     * Adds "/<dir>/" to the .gitignore of the project root.
     *
     * @return bool Whether the line was added
     */
    public static function ensure(string $rootDir, string $dir, string $comment = 'Logs and databases pulled by magesync'): bool
    {
        $file = $rootDir . '/.gitignore';
        $line = '/' . trim($dir, '/') . '/';
        $content = is_file($file) ? (string) file_get_contents($file) : '';

        foreach (preg_split('/\R/', $content) ?: [] as $existing) {
            if (in_array(trim($existing), [$line, rtrim($line, '/'), ltrim($line, '/'), trim($line, '/')], true)) {
                return false;
            }
        }

        $prefix = $content === '' || str_ends_with($content, "\n") ? '' : "\n";
        file_put_contents($file, $prefix . "# " . $comment . "\n" . $line . "\n", FILE_APPEND);

        return true;
    }

    /**
     * Whether git ignores the directory; null when the project is not in git.
     */
    public static function isIgnored(string $rootDir, string $dir): ?bool
    {
        $process = new Process(['git', 'check-ignore', '-q', '--', trim($dir, '/') . '/magesync-check'], $rootDir);
        $process->run();

        return match ($process->getExitCode()) {
            0 => true,
            1 => false,
            default => null,
        };
    }
}

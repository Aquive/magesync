<?php declare(strict_types=1);

namespace Magesync\Media;

use Magesync\Config\ConfigException;
use Magesync\Config\Host;
use Magesync\Config\ProjectConfig;
use Magesync\Remote\Ssh;

/**
 * Pulls the media directory of a server into the project with rsync: incremental, so after the first time only new and
 * changed files are transferred. Only options that both rsync and the openrsync of macOS know are used.
 *
 * The source ends with "/", so rsync follows a symlinked media directory, such as the shared directory of Deployer.
 */
final class MediaSync
{
    /**
     * Left out of every pull: what Magento makes again, and files with personal data, which stay on the server like the
     * data in the database. Patterns starting with "/" are anchored at the media directory.
     */
    public const DEFAULT_EXCLUDE = [
        '/catalog/product/cache/',  // resized product images, made again on the first page view
        '/tmp/',
        '/captcha/',
        '.thumbs*/',                // thumbnails of the media gallery in the admin
        '/customer/',               // files uploaded by customers
        '/customer_address/',
        '/import/',
        '/export/',
        '/importexport/',
        '/analytics/',              // the export for Adobe Commerce Reporting
        '*.sql',
        '*.sql.gz',
    ];

    /** Directories in the project where the Magento root may be, the project root first */
    private const MAGENTO_ROOTS = ['', 'src', 'magento', 'htdocs', 'www', 'web'];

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
    public function build(Host $host, ProjectConfig $config, string $targetDir, bool $delete): array
    {
        // One line per transferred file or directory, with its size, for the progress
        $command = [$this->rsyncBinary, '-rltz', '--partial', '--out-format=%l %n', '-e', $this->ssh->rsyncShell($host)];

        if ($delete) {
            // Excluded files, such as the local image cache, stay: there is no --delete-excluded
            $command[] = '--delete';
        }
        foreach (self::excludes($config) as $pattern) {
            $command[] = '--exclude=' . $pattern;
        }

        $command[] = $host->ssh . ':' . rtrim(Ssh::remotePath($host, $config->media->path), '/') . '/';
        $command[] = rtrim($targetDir, '/') . '/';

        return $command;
    }

    /**
     * @return string[]
     */
    public static function excludes(ProjectConfig $config): array
    {
        return array_values(array_unique([...self::DEFAULT_EXCLUDE, ...$config->media->exclude]));
    }

    /**
     * The media directory in the project, relative to its root: media.target, or pub/media of the Magento root.
     */
    public static function target(ProjectConfig $config): string
    {
        if ($config->media->target !== null) {
            return $config->media->target;
        }

        foreach (self::MAGENTO_ROOTS as $dir) {
            $root = $config->rootDir . ($dir !== '' ? '/' . $dir : '');
            if (is_file($root . '/bin/magento') || is_file($root . '/app/etc/env.php') || is_file($root . '/app/etc/config.php')) {
                return ltrim($dir . '/pub/media', '/');
            }
        }

        throw new ConfigException(sprintf(
            'Could not find the Magento root in %s (a directory with bin/magento). Set media.target in %s, such as'
            . ' "target: pub/media".',
            $config->rootDir,
            ProjectConfig::FILE_NAME
        ));
    }
}

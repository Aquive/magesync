<?php declare(strict_types=1);

namespace Magesync\Config;

/**
 * The values of a project config end up in rsync and ssh commands that run on a server with your ssh key, so they are
 * limited to characters that can never be read as a shell command or a command line option.
 */
final class Rules
{
    private const NAME = '/^[a-z0-9][a-z0-9_-]{0,63}$/';
    private const SSH = '/^([A-Za-z0-9][A-Za-z0-9._-]*@)?[A-Za-z0-9][A-Za-z0-9._-]*$/';
    private const PATH = '#^(~/|/)?([A-Za-z0-9_][A-Za-z0-9._-]*/)*([A-Za-z0-9_][A-Za-z0-9._-]*)?/?$#';
    private const PATTERN = '/^[A-Za-z0-9._*?\[\]-]+$/';
    private const EXCLUDE = '#^/?[A-Za-z0-9._*?\[\]][A-Za-z0-9._*?\[\]-]*(/[A-Za-z0-9._*?\[\]][A-Za-z0-9._*?\[\]-]*)*/?$#';

    public static function isName(mixed $value): bool
    {
        return is_string($value) && preg_match(self::NAME, $value) === 1;
    }

    public static function isSsh(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 255 && preg_match(self::SSH, $value) === 1;
    }

    /**
     * A path on the server: absolute, relative to the home directory (~/) or relative to the application root.
     */
    public static function isPath(mixed $value): bool
    {
        return is_string($value)
            && $value !== ''
            && strlen($value) <= 1024
            && preg_match(self::PATH, $value) === 1
            && !self::hasDotSegment($value);
    }

    /**
     * A directory inside the project: relative, without "..".
     */
    public static function isProjectDir(mixed $value): bool
    {
        return self::isPath($value)
            && !str_starts_with($value, '/')
            && !str_starts_with($value, '~')
            && trim($value, '/') !== '';
    }

    /**
     * An rsync include pattern for file names, such as "access.log*".
     */
    public static function isPattern(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 255 && preg_match(self::PATTERN, $value) === 1;
    }

    /**
     * An rsync exclude pattern, such as "/catalog/product/cache/" (anchored at the media directory) or "*.mp4".
     */
    public static function isExcludePattern(mixed $value): bool
    {
        return is_string($value)
            && strlen($value) <= 255
            && preg_match(self::EXCLUDE, $value) === 1
            && !self::hasDotSegment(trim($value, '/'));
    }

    private static function hasDotSegment(string $path): bool
    {
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return true;
            }
        }

        return false;
    }
}

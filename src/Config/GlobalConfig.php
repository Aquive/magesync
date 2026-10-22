<?php declare(strict_types=1);

namespace Magesync\Config;

use Magesync\Preset\Source;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The user's own settings in ~/.config/magesync (or $XDG_CONFIG_HOME/magesync, or $MAGESYNC_HOME): extra presets,
 * the trusted project configs and the ssh connection sockets.
 */
final class GlobalConfig
{
    private ?array $presets = null;

    public function __construct(private readonly string $dir)
    {
    }

    public static function fromEnvironment(): self
    {
        $dir = getenv('MAGESYNC_HOME') ?: null;

        if ($dir === null) {
            $base = getenv('XDG_CONFIG_HOME') ?: (getenv('HOME') ?: sys_get_temp_dir()) . '/.config';
            $dir = rtrim($base, '/') . '/magesync';
        }

        return new self($dir);
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function ensureDir(): string
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0700, true);
        }

        return $this->dir;
    }

    /**
     * Presets from config.yml:
     *
     *     presets:
     *       php-fpm:
     *         - path: /var/log/php-fpm/
     *           include: ['*.log*']
     *
     * @return array<string, Source[]>
     */
    public function presets(): array
    {
        if ($this->presets !== null) {
            return $this->presets;
        }

        $file = $this->dir . '/config.yml';
        if (!is_file($file)) {
            return $this->presets = [];
        }

        try {
            $data = Yaml::parse((string) file_get_contents($file));
        } catch (ParseException $exception) {
            throw ConfigException::invalid($file, [$exception->getMessage()]);
        }

        $errors = [];
        $presets = [];
        foreach ((is_array($data) ? $data['presets'] ?? [] : []) as $name => $sources) {
            if (!Rules::isName($name) || !is_array($sources)) {
                $errors[] = sprintf('presets.%s must be a list of sources with a path', $name);
                continue;
            }
            foreach ($sources as $source) {
                $path = is_array($source) ? $source['path'] ?? null : null;
                $include = is_array($source) ? $source['include'] ?? [] : null;

                if (!Rules::isPath($path) || !is_array($include) || array_filter($include, fn ($p) => !Rules::isPattern($p)) !== []) {
                    $errors[] = sprintf('presets.%s: every source needs a path, and include must be a list of file name patterns', $name);
                    continue;
                }
                $presets[$name][] = new Source($name, $path, array_values($include));
            }
        }

        if ($errors !== []) {
            throw ConfigException::invalid($file, $errors);
        }

        return $this->presets = $presets;
    }
}

<?php declare(strict_types=1);

namespace Magesync\Config;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads .magesync.yml as data only: no PHP, no YAML tags or objects, unknown keys are errors.
 */
final class ConfigLoader
{
    private const TOP_KEYS = ['hosts', 'logs', 'db', 'media', 'dest', 'keep'];
    private const HOST_KEYS = ['ssh', 'app_path', 'port'];
    private const LOG_KEYS = ['presets', 'files'];
    private const DB_KEYS = ['config', 'gdpr_dump', 'keep'];
    private const MEDIA_KEYS = ['path', 'target', 'exclude'];

    /**
     * Finds the nearest .magesync.yml from $dir upwards.
     */
    public function find(string $dir): ?string
    {
        $dir = realpath($dir) ?: $dir;

        while (true) {
            $file = $dir . '/' . ProjectConfig::FILE_NAME;
            if (is_file($file)) {
                return $file;
            }

            $parent = dirname($dir);
            if ($parent === $dir) {
                return null;
            }
            $dir = $parent;
        }
    }

    public function loadFrom(string $dir): ProjectConfig
    {
        $file = $this->find($dir);
        if ($file === null) {
            throw new ConfigException(sprintf(
                'No %s found in %s or a parent directory. Run "magesync init" in the project root.',
                ProjectConfig::FILE_NAME,
                $dir
            ));
        }

        return $this->load($file);
    }

    public function load(string $file): ProjectConfig
    {
        try {
            $data = Yaml::parse((string) file_get_contents($file));
        } catch (ParseException $exception) {
            throw ConfigException::invalid($file, [$exception->getMessage()]);
        }

        return $this->fromArray(is_array($data) ? $data : [], dirname($file), $file);
    }

    public function fromArray(array $data, string $rootDir, string $file = ProjectConfig::FILE_NAME): ProjectConfig
    {
        $errors = [];

        foreach (array_diff(array_keys($data), self::TOP_KEYS) as $key) {
            $errors[] = sprintf('unknown key "%s", allowed: %s', $key, implode(', ', self::TOP_KEYS));
        }

        $hosts = $this->hosts($data['hosts'] ?? null, $errors);
        // Without a logs section, a project gets the Magento logs
        [$presets, $files] = $this->logs($data['logs'] ?? ['presets' => ['magento']], $errors);

        $db = $this->db($data['db'] ?? [], $errors);
        $media = $this->media($data['media'] ?? [], $errors);

        $dest = $data['dest'] ?? ProjectConfig::DEFAULT_DEST;
        if (!Rules::isProjectDir($dest)) {
            $errors[] = 'dest must be a directory inside the project, such as "magesync"';
        }

        $keep = $data['keep'] ?? ProjectConfig::DEFAULT_KEEP;
        if (!is_int($keep) || $keep < 1 || $keep > 1000) {
            $errors[] = 'keep must be a number from 1 to 1000';
        }

        if ($errors !== []) {
            throw ConfigException::invalid($file, $errors);
        }

        return new ProjectConfig($rootDir, $hosts, $presets, $files, rtrim($dest, '/'), $keep, $db, $media);
    }

    /**
     * @return array<string, Host>
     */
    private function hosts(mixed $hosts, array &$errors): array
    {
        if (!is_array($hosts) || $hosts === []) {
            $errors[] = 'hosts must list at least one host';
            return [];
        }

        $result = [];
        foreach ($hosts as $name => $host) {
            $label = sprintf('hosts.%s', $name);

            if (!Rules::isName($name)) {
                $errors[] = sprintf('%s: a host name has lowercase letters, digits, "-" and "_" only', $label);
                continue;
            }
            if (!is_array($host)) {
                $errors[] = sprintf('%s must have ssh and app_path', $label);
                continue;
            }
            foreach (array_diff(array_keys($host), self::HOST_KEYS) as $key) {
                $errors[] = sprintf('%s: unknown key "%s", allowed: %s', $label, $key, implode(', ', self::HOST_KEYS));
            }

            $ssh = $host['ssh'] ?? null;
            $appPath = $host['app_path'] ?? null;
            $port = $host['port'] ?? null;

            if (!Rules::isSsh($ssh)) {
                $errors[] = sprintf('%s.ssh must be user@host or an alias from ~/.ssh/config', $label);
            }
            if (!Rules::isPath($appPath)) {
                $errors[] = sprintf('%s.app_path must be a path without spaces, quotes or ".."', $label);
            }
            if ($port !== null && (!is_int($port) || $port < 1 || $port > 65535)) {
                $errors[] = sprintf('%s.port must be a number from 1 to 65535', $label);
            }

            if (Rules::isSsh($ssh) && Rules::isPath($appPath)) {
                $result[$name] = new Host($name, $ssh, rtrim($appPath, '/') ?: '/', is_int($port) ? $port : null);
            }
        }

        return $result;
    }

    /**
     * @return array{0: string[], 1: string[]}
     */
    private function logs(mixed $logs, array &$errors): array
    {
        if (!is_array($logs)) {
            $errors[] = 'logs must have presets and/or files';
            return [[], []];
        }
        foreach (array_diff(array_keys($logs), self::LOG_KEYS) as $key) {
            $errors[] = sprintf('logs: unknown key "%s", allowed: %s', $key, implode(', ', self::LOG_KEYS));
        }

        $presets = $logs['presets'] ?? [];
        $files = $logs['files'] ?? [];

        if (!is_array($presets) || array_filter($presets, fn ($preset) => !Rules::isName($preset)) !== []) {
            $errors[] = 'logs.presets must be a list of preset names';
            $presets = [];
        }
        if (!is_array($files) || array_filter($files, fn ($path) => !Rules::isPath($path)) !== []) {
            $errors[] = 'logs.files must be a list of paths without spaces, quotes, wildcards or ".."';
            $files = [];
        }
        if ($presets === [] && $files === [] && is_array($logs['presets'] ?? []) && is_array($logs['files'] ?? [])) {
            $errors[] = 'logs must have at least one preset or file';
        }

        return [array_values($presets), array_values($files)];
    }

    private function media(mixed $media, array &$errors): MediaConfig
    {
        if (!is_array($media)) {
            $errors[] = 'media must have path, target and/or exclude';
            return new MediaConfig();
        }
        foreach (array_diff(array_keys($media), self::MEDIA_KEYS) as $key) {
            $errors[] = sprintf('media: unknown key "%s", allowed: %s', $key, implode(', ', self::MEDIA_KEYS));
        }

        $path = $media['path'] ?? MediaConfig::DEFAULT_PATH;
        $target = $media['target'] ?? null;
        $exclude = $media['exclude'] ?? [];

        if (!Rules::isPath($path) || in_array(trim((string) $path, '/'), ['', '~'], true)) {
            $errors[] = 'media.path must be the media directory on the server, such as "pub/media/"';
            $path = MediaConfig::DEFAULT_PATH;
        }
        if ($target !== null && !Rules::isProjectDir($target)) {
            $errors[] = 'media.target must be a directory inside the project, such as "pub/media"';
            $target = null;
        }
        if (!is_array($exclude) || array_filter($exclude, fn ($pattern) => !Rules::isExcludePattern($pattern)) !== []) {
            $errors[] = 'media.exclude must be a list of rsync patterns, such as "/wysiwyg/video/" or "*.mp4"';
            $exclude = [];
        }

        return new MediaConfig(
            rtrim($path, '/') . '/',
            $target !== null ? rtrim($target, '/') : null,
            array_values($exclude)
        );
    }

    private function db(mixed $db, array &$errors): DbConfig
    {
        if (!is_array($db)) {
            $errors[] = 'db must have config, gdpr_dump and/or keep';
            return new DbConfig();
        }
        foreach (array_diff(array_keys($db), self::DB_KEYS) as $key) {
            $errors[] = sprintf('db: unknown key "%s", allowed: %s', $key, implode(', ', self::DB_KEYS));
        }

        $config = $db['config'] ?? DbConfig::DEFAULT_CONFIG;
        $gdprDump = $db['gdpr_dump'] ?? DbConfig::DEFAULT_GDPR_DUMP;
        $keep = $db['keep'] ?? DbConfig::DEFAULT_KEEP;

        if (!Rules::isProjectDir($config) || str_ends_with($config, '/')) {
            $errors[] = 'db.config must be a file inside the project, such as "gdpr-dump.yaml"';
        }
        if (!Rules::isPath($gdprDump) || str_ends_with($gdprDump, '/')) {
            $errors[] = 'db.gdpr_dump must be the path of gdpr-dump on the server, such as "~/bin/gdpr-dump"';
        }
        if (!is_int($keep) || $keep < 1 || $keep > 1000) {
            $errors[] = 'db.keep must be a number from 1 to 1000';
        }

        return new DbConfig(
            is_string($config) ? $config : DbConfig::DEFAULT_CONFIG,
            is_string($gdprDump) ? $gdprDump : DbConfig::DEFAULT_GDPR_DUMP,
            is_int($keep) ? $keep : DbConfig::DEFAULT_KEEP
        );
    }
}

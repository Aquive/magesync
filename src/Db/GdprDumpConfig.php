<?php declare(strict_types=1);

namespace Magesync\Db;

use Magesync\Config\ConfigException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The gdpr-dump config of the project. It is sent as it is to gdpr-dump on the server with every dump, so the dump
 * follows the config in your working copy, also when you changed it without committing.
 *
 * magesync adds the database connection of app/etc/env.php on the server and takes the dump from stdout. So the config
 * leaves out the database and the output, and extends only built-in templates: gdpr-dump looks for other files
 * relative to the config, which is in a temporary directory on the server.
 */
final class GdprDumpConfig
{
    private const TEMPLATE = '/^[a-z][a-z0-9]{0,31}$/';

    public const EXAMPLE = <<<'YAML'
extends: 'magento2'
version: '2.4.7'

tables:
    sales_order:
        where: 'created_at > date_sub(now(), interval 60 day)'
    quote:
        where: 'created_at > date_sub(now(), interval 60 day)'
YAML;

    private function __construct(
        public readonly string $file,
        public readonly string $yaml,
        public readonly array $data
    ) {
    }

    public static function load(string $file): self
    {
        if (!is_file($file)) {
            throw new ConfigException(sprintf(
                "%s not found. It tells gdpr-dump what to anonymize, for example:\n\n%s\n",
                $file,
                self::EXAMPLE
            ));
        }

        return self::fromYaml((string) file_get_contents($file), $file);
    }

    public static function fromYaml(string $yaml, string $file): self
    {
        try {
            $data = Yaml::parse($yaml, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $exception) {
            throw ConfigException::invalid($file, [$exception->getMessage()]);
        }

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw ConfigException::invalid($file, ['must be a mapping, such as "extends: magento2"']);
        }

        $errors = [];
        if (array_key_exists('database', $data)) {
            $errors[] = 'leave out database: magesync uses the connection of app/etc/env.php on the server';
        }
        foreach (['output', 'compress'] as $key) {
            if (is_array($data['dump'] ?? null) && array_key_exists($key, $data['dump'])) {
                $errors[] = sprintf('leave out dump.%s: magesync takes the dump from stdout and compresses it', $key);
            }
        }
        $extends = $data['extends'] ?? [];
        foreach (is_array($extends) ? $extends : [$extends] as $template) {
            if (!is_string($template) || preg_match(self::TEMPLATE, $template) !== 1) {
                $errors[] = 'extends can only name built-in templates such as magento2: the config reaches gdpr-dump'
                    . ' in a temporary directory, where it cannot find other files';
                break;
            }
        }

        // The server adds the connection as the last line, which must stay a key of the top mapping
        $database = ['host' => 'localhost', 'password' => "a'b\"c\\d"];
        if ($errors === [] && !self::parsesWith(self::withDatabase($yaml, $database), $data + ['database' => $database])) {
            $errors[] = 'must be one YAML document in block style, without "..." or "---" after it';
        }

        if ($errors !== []) {
            throw ConfigException::invalid($file, $errors);
        }

        return new self($file, $yaml, $data);
    }

    /**
     * The config as gdpr-dump receives it on the server. DatabaseDump::WRAPPER does the same in PHP on the server.
     */
    public static function withDatabase(string $yaml, array $database): string
    {
        return $yaml . "\ndatabase: " . json_encode($database, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /**
     * The built-in templates the config extends, such as magento2.
     *
     * @return string[]
     */
    public function templates(): array
    {
        return array_values((array) ($this->data['extends'] ?? []));
    }

    private static function parsesWith(string $yaml, array $expected): bool
    {
        try {
            return Yaml::parse($yaml) === $expected;
        } catch (ParseException) {
            return false;
        }
    }
}

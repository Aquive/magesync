<?php declare(strict_types=1);

namespace Magesync\Preset;

use Magesync\Config\ConfigException;
use Magesync\Config\GlobalConfig;
use Magesync\Config\ProjectConfig;

final class PresetRegistry
{
    public function __construct(private readonly GlobalConfig $globalConfig)
    {
    }

    /**
     * @return array<string, array{sources: Source[], label: string, description: string}>
     */
    public function all(): array
    {
        $presets = [
            'magento' => [
                'sources' => [new Source('magento', 'var/log/')],
                'label' => 'Magento logs',
                'description' => 'Magento logs: var/log',
            ],
            'magento-reports' => [
                'sources' => [new Source('magento-reports', 'var/report/')],
                'label' => 'Magento reports',
                'description' => 'Magento error reports: var/report (can be many files)',
            ],
            'nginx' => [
                'sources' => [new Source('nginx', '/var/log/nginx/', ['access.log*', 'error.log*'])],
                'label' => 'Nginx logs',
                'description' => 'Nginx access and error logs in /var/log/nginx (as on Hypernode), rotated files included',
            ],
        ];

        foreach ($this->globalConfig->presets() as $name => $sources) {
            $presets[$name] = [
                'sources' => $sources,
                'label' => $name,
                'description' => sprintf('Own preset from %s/config.yml', $this->globalConfig->dir()),
            ];
        }

        return $presets;
    }

    /**
     * A readable name for a source name, such as "Nginx logs" for nginx.
     */
    public function label(string $name): string
    {
        return $name === 'files' ? 'Extra files' : $this->all()[$name]['label'] ?? $name;
    }

    /**
     * Earlier names of presets, still accepted in existing configs.
     */
    private const RENAMED = ['hypernode-nginx' => 'nginx'];

    /**
     * The sources of the project's presets and files, optionally only those named in $only.
     *
     * @param string[] $only Preset names, or "files" for the files of the project config
     * @return Source[]
     */
    public function sourcesFor(ProjectConfig $config, array $only = []): array
    {
        $presets = $this->all();
        $sources = [];

        foreach ($config->presets as $name) {
            $name = self::RENAMED[$name] ?? $name;
            if (!isset($presets[$name])) {
                throw new ConfigException(sprintf(
                    'Unknown preset "%s" in %s. Available: %s',
                    $name,
                    ProjectConfig::FILE_NAME,
                    implode(', ', array_keys($presets))
                ));
            }
            array_push($sources, ...$presets[$name]['sources']);
        }

        foreach ($config->files as $path) {
            $sources[] = new Source('files', $path);
        }

        if ($only !== []) {
            $known = array_unique(array_map(fn (Source $source) => $source->name, $sources));
            $unknown = array_diff($only, $known);
            if ($unknown !== []) {
                throw new ConfigException(sprintf(
                    'Nothing to pull for --only=%s. This project has: %s',
                    implode(',', $unknown),
                    implode(', ', $known)
                ));
            }
            $sources = array_values(array_filter($sources, fn (Source $source) => in_array($source->name, $only, true)));
        }

        return $sources;
    }
}

<?php declare(strict_types=1);

namespace Magesync\Config;

/**
 * The media section of .magesync.yml. Everything has a default: without the section, the media directory of the
 * application root on the server is pulled into pub/media of the Magento root in the project.
 */
final class MediaConfig
{
    public const DEFAULT_PATH = 'pub/media/';

    /**
     * @param string|null $target A directory inside the project; null to find pub/media of the Magento root
     * @param string[] $exclude rsync patterns on top of MediaSync::DEFAULT_EXCLUDE
     */
    public function __construct(
        public readonly string $path = self::DEFAULT_PATH,
        public readonly ?string $target = null,
        public readonly array $exclude = []
    ) {
    }
}

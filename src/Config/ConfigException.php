<?php declare(strict_types=1);

namespace Magesync\Config;

use RuntimeException;

class ConfigException extends RuntimeException
{
    /**
     * @param string[] $errors
     */
    public static function invalid(string $file, array $errors): self
    {
        return new self(sprintf("%s is not valid:\n  - %s", $file, implode("\n  - ", $errors)));
    }
}

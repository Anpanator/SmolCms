<?php

declare(strict_types=1);

namespace SmolCms\Config;

/**
 * Loads the optional, git-ignored local configuration before the tracked
 * defaults. A local file can call define() for any constant in config.php;
 * config.php only defines defaults that are not already set.
 */
final class ConfigLoader
{
    public const string LOCAL_CONFIG_FILENAME = 'config.local.php';

    public function load(string $rootDirectory): void
    {
        $rootDirectory = rtrim($rootDirectory, '/');
        $localConfigFile = $rootDirectory . '/' . self::LOCAL_CONFIG_FILENAME;
        if (is_file($localConfigFile)) {
            require_once $localConfigFile;
        }

        require_once $rootDirectory . '/config.php';
    }

    /**
     * Defines a configuration constant only when a local file has not set it.
     */
    public static function defineIfUndefined(string $name, mixed $value): void
    {
        if (!defined($name)) {
            define($name, $value);
        }
    }
}

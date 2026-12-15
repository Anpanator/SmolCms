<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\Config\ConfigLoader;
use SmolCms\TestUtils\FileSystemTestUtils;
use SmolCms\TestUtils\SimpleTestCase;

class ConfigLoaderTest extends SimpleTestCase
{
    public function testLoadAppliesLocalOverridesBeforeTrackedDefaults(): void
    {
        $root = FileSystemTestUtils::createTemporaryDirectory('smolcms-config-loader');
        $overrideConstant = 'SMOLCMS_TEST_LOCAL_OVERRIDE_'
            . (random_bytes(5) |> bin2hex(...) |> strtoupper(...));
        $defaultConstant = 'SMOLCMS_TEST_DEFAULT_'
            . (random_bytes(5) |> bin2hex(...) |> strtoupper(...));
        $localConfig = "<?php\ndeclare(strict_types=1);\ndefine('$overrideConstant', 'local');\n";
        $defaultConfig = "<?php\ndeclare(strict_types=1);\n"
            . "\\SmolCms\\Config\\ConfigLoader::defineIfUndefined('$overrideConstant', 'default');\n"
            . "\\SmolCms\\Config\\ConfigLoader::defineIfUndefined('$defaultConstant', 'default');\n";

        self::assertNotFalse(file_put_contents($root . '/config.local.php', $localConfig));
        self::assertNotFalse(file_put_contents($root . '/config.php', $defaultConfig));

        try {
            (new ConfigLoader())->load($root);

            self::assertSame('local', constant($overrideConstant));
            self::assertSame('default', constant($defaultConstant));
        } finally {
            FileSystemTestUtils::removeDirectoryRecursive($root);
        }
    }

    public function testLoadUsesDefaultsWhenNoLocalFileExists(): void
    {
        $root = FileSystemTestUtils::createTemporaryDirectory('smolcms-config-loader');
        $defaultConstant = 'SMOLCMS_TEST_DEFAULT_ONLY_'
            . (random_bytes(5) |> bin2hex(...) |> strtoupper(...));
        $defaultConfig = "<?php\ndeclare(strict_types=1);\n"
            . "\\SmolCms\\Config\\ConfigLoader::defineIfUndefined('$defaultConstant', 'default');\n";
        self::assertNotFalse(file_put_contents($root . '/config.php', $defaultConfig));

        try {
            (new ConfigLoader())->load($root);

            self::assertSame('default', constant($defaultConstant));
        } finally {
            FileSystemTestUtils::removeDirectoryRecursive($root);
        }
    }

    public function testLocalConfigFileIsIgnoredByGitAndDocker(): void
    {
        self::assertSame('config.local.php', ConfigLoader::LOCAL_CONFIG_FILENAME);

        $gitignore = file_get_contents(ROOT_DIR . '/.gitignore');
        self::assertIsString($gitignore);
        self::assertStringContainsString('/config.local.php', $gitignore);

        $dockerignore = file_get_contents(ROOT_DIR . '/.dockerignore');
        self::assertIsString($dockerignore);
        self::assertStringContainsString('config.local.php', $dockerignore);
    }
}

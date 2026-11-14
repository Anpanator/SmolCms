<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\Config\ConfigLoader;
use SmolCms\TestUtils\SimpleTestCase;

class ConfigLoaderTest extends SimpleTestCase
{
    public function testLoadAppliesLocalOverridesBeforeTrackedDefaults(): void
    {
        $root = $this->createTemporaryRoot();
        $overrideConstant = 'SMOLCMS_TEST_LOCAL_OVERRIDE_' . strtoupper(bin2hex(random_bytes(5)));
        $defaultConstant = 'SMOLCMS_TEST_DEFAULT_' . strtoupper(bin2hex(random_bytes(5)));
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
            $this->removeTemporaryRoot($root);
        }
    }

    public function testLoadUsesDefaultsWhenNoLocalFileExists(): void
    {
        $root = $this->createTemporaryRoot();
        $defaultConstant = 'SMOLCMS_TEST_DEFAULT_ONLY_' . strtoupper(bin2hex(random_bytes(5)));
        $defaultConfig = "<?php\ndeclare(strict_types=1);\n"
            . "\\SmolCms\\Config\\ConfigLoader::defineIfUndefined('$defaultConstant', 'default');\n";
        self::assertNotFalse(file_put_contents($root . '/config.php', $defaultConfig));

        try {
            (new ConfigLoader())->load($root);

            self::assertSame('default', constant($defaultConstant));
        } finally {
            $this->removeTemporaryRoot($root);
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

    private function createTemporaryRoot(): string
    {
        $root = sys_get_temp_dir() . '/smolcms-config-loader-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root, 0777, true));

        return $root;
    }

    private function removeTemporaryRoot(string $root): void
    {
        foreach (['config.local.php', 'config.php'] as $fileName) {
            $path = $root . '/' . $fileName;
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir($root)) {
            rmdir($root);
        }
    }
}

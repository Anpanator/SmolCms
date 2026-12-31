<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use SmolCms\Config\ConfigLoader;
use SmolCms\TestUtils\SimpleTestCase;

class LocalConfigIgnoreTest extends SimpleTestCase
{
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

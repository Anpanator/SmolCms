<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\TestUtils\SimpleTestCase;

class UploadLimitsConfigurationTest extends SimpleTestCase
{
    public function testPhpUploadLimitsMatchTheTenFileRequestBudget(): void
    {
        foreach (['php-dev.ini', 'php-prod.ini'] as $filename) {
            $configuration = file_get_contents(dirname(__DIR__, 2) . '/docker/' . $filename);
            self::assertIsString($configuration);

            self::assertStringContainsString('upload_max_filesize = 25M', $configuration, $filename);
            self::assertStringContainsString('post_max_size = 105M', $configuration, $filename);
            self::assertStringContainsString('MAX_FILES = 10', $configuration, $filename);
            self::assertStringContainsString('100 MiB', $configuration, $filename);
        }
    }

    public function testNginxBodyLimitLeavesRoomForMultipartOverhead(): void
    {
        foreach (['docker/nginx.conf', 'private/references/nginx.conf'] as $filename) {
            $configuration = file_get_contents(dirname(__DIR__, 2) . '/' . $filename);
            self::assertIsString($configuration);

            self::assertStringContainsString('client_max_body_size 105m;', $configuration, $filename);
            self::assertStringContainsString('MAX_FILES = 10', $configuration, $filename);
        }
    }
}

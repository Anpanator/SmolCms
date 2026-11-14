<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\TestUtils\SimpleTestCase;

class DirectoryWhitelistTest extends SimpleTestCase
{
    public function testSystemTempIsOnlyWhitelistedWhenUploadTmpDirIsUnusable(): void
    {
        $uploadTmpDir = ini_get('upload_tmp_dir');
        $usable = is_string($uploadTmpDir)
            && $uploadTmpDir !== ''
            && is_dir($uploadTmpDir)
            && is_writable($uploadTmpDir);

        self::assertSame($usable ? [] : [PHP_TEMP_DIR], PHP_TEMP_DIR_WHITELIST_ENTRIES);
        if ($usable) {
            self::assertNotContains(PHP_TEMP_DIR, FS_DIRECTORY_WHITELIST);
        } else {
            self::assertContains(PHP_TEMP_DIR, FS_DIRECTORY_WHITELIST);
        }
    }
}

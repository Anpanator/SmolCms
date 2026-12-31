<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use SmolCms\TestUtils\SimpleTestCase;

class DirectoryWhitelistTest extends SimpleTestCase
{
    public function testAssetVersioningDirectoriesAreWhitelisted(): void
    {
        self::assertContains(ROOT_DIR . '/public/js', FS_DIRECTORY_WHITELIST);
        self::assertContains(ROOT_DIR . '/public/css', FS_DIRECTORY_WHITELIST);
        self::assertContains(ROOT_DIR . '/private/assets', FS_APP_LEVEL_WHITELIST);
        self::assertContains(ROOT_DIR . '/public/js', FS_APP_LEVEL_WHITELIST);
        self::assertContains(ROOT_DIR . '/public/css', FS_APP_LEVEL_WHITELIST);
    }

    public function testSystemTempIsWhitelistedOnlyWhenUploadTmpDirIsUnusable(): void
    {
        $usable = $this->evaluateWhitelist(sys_get_temp_dir());
        self::assertSame([], $usable['entries']);
        self::assertNotContains($usable['temp'], $usable['whitelist']);

        $unusablePath = sys_get_temp_dir() . '/smolcms-missing-upload-tmp-' . bin2hex(random_bytes(6));
        self::assertDirectoryDoesNotExist($unusablePath);
        $unusable = $this->evaluateWhitelist($unusablePath);
        self::assertSame([$unusable['temp']], $unusable['entries']);
        self::assertContains($unusable['temp'], $unusable['whitelist']);
    }

    /**
     * Boots the constants and tracked configuration in a fresh PHP process so
     * the real upload_tmp_dir usability drives the system-temp whitelist.
     *
     * @return array{entries: list<string>, whitelist: list<string>, temp: string}
     */
    private function evaluateWhitelist(string $uploadTmpDir): array
    {
        $bootstrap = <<<'PHP'
        declare(strict_types=1);
        require $argv[1] . '/constants.php';
        require $argv[1] . '/config.php';
        echo json_encode([
            'entries' => PHP_TEMP_DIR_WHITELIST_ENTRIES,
            'whitelist' => FS_DIRECTORY_WHITELIST,
            'temp' => PHP_TEMP_DIR,
        ], JSON_THROW_ON_ERROR);
        PHP;

        $process = proc_open(
            [PHP_BINARY, '-d', 'upload_tmp_dir=' . $uploadTmpDir, '-r', $bootstrap, ROOT_DIR],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', $stderr);
        $whitelist = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($whitelist);
        self::assertArrayHasKey('entries', $whitelist);
        self::assertArrayHasKey('whitelist', $whitelist);
        self::assertArrayHasKey('temp', $whitelist);

        /** @var array{entries: list<string>, whitelist: list<string>, temp: string} $whitelist */
        return $whitelist;
    }
}

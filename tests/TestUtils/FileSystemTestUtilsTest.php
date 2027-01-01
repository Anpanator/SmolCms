<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

class FileSystemTestUtilsTest extends SimpleTestCase
{
    public function testCreateTemporaryDirectoryUsesHomeScratchAndIsUnique(): void
    {
        $home = getenv('HOME');
        self::assertIsString($home);
        $expectedScratchRoot = rtrim($home, '/') . '/tmp';
        $first = FileSystemTestUtils::createTemporaryDirectory('smolcms-test-utils');
        $second = FileSystemTestUtils::createTemporaryDirectory('smolcms-test-utils');

        try {
            self::assertSame($expectedScratchRoot, FileSystemTestUtils::getScratchDirectory());
            self::assertDirectoryExists($first);
            self::assertDirectoryExists($second);
            self::assertNotSame($first, $second);
            self::assertStringStartsWith($expectedScratchRoot . '/smolcms-test-utils-', $first);
            self::assertNotFalse(file_put_contents($first . '/nested.txt', 'content'));
            self::assertFileExists($first . '/nested.txt');
        } finally {
            if (is_dir($first)) {
                FileSystemTestUtils::removeDirectoryRecursive($first);
            }
            if (is_dir($second)) {
                FileSystemTestUtils::removeDirectoryRecursive($second);
            }
        }
    }

    public function testCreateTemporaryFileCreatesUniqueFilesInHomeScratch(): void
    {
        $first = FileSystemTestUtils::createTemporaryFile('smolcms-test-file-');
        $second = FileSystemTestUtils::createTemporaryFile('smolcms-test-file-');

        try {
            self::assertFileExists($first);
            self::assertFileExists($second);
            self::assertNotSame($first, $second);
            self::assertSame(FileSystemTestUtils::getScratchDirectory(), dirname($first));
            self::assertSame(FileSystemTestUtils::getScratchDirectory(), dirname($second));
            self::assertStringStartsWith('smolcms-test-file-', basename($first));
        } finally {
            if (is_file($first)) {
                unlink($first);
            }
            if (is_file($second)) {
                unlink($second);
            }
        }
    }

    public function testRemoveDatabaseFilesRemovesTheDatabaseAndSidecars(): void
    {
        $databaseFile = FileSystemTestUtils::createTemporaryDatabaseFile('smolcms-test-db-');

        try {
            self::assertFileExists($databaseFile);
            self::assertSame(FileSystemTestUtils::getScratchDirectory(), dirname($databaseFile));
            foreach (['-wal', '-shm', '-journal'] as $suffix) {
                self::assertNotFalse(file_put_contents($databaseFile . $suffix, 'sidecar'));
            }

            FileSystemTestUtils::removeDatabaseFiles($databaseFile);

            self::assertFileDoesNotExist($databaseFile);
            foreach (['-wal', '-shm', '-journal'] as $suffix) {
                self::assertFileDoesNotExist($databaseFile . $suffix);
            }
        } finally {
            FileSystemTestUtils::removeDatabaseFiles($databaseFile);
        }
    }
}

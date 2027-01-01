<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use RuntimeException;

/** Shared filesystem cleanup for tests that create temporary files and directories. */
final class FileSystemTestUtils
{
    private function __construct()
    {
    }

    /** Returns the user scratch root (~/tmp), creating it when necessary. */
    public static function getScratchDirectory(): string
    {
        $home = getenv('HOME');
        if (!is_string($home) || $home === '' || !str_starts_with($home, '/')) {
            throw new RuntimeException('HOME must be an absolute path to create test scratch files.');
        }
        $scratchDirectory = rtrim($home, '/') . '/tmp';
        if (!is_dir($scratchDirectory) && !mkdir($scratchDirectory, 0777, true) && !is_dir($scratchDirectory)) {
            throw new RuntimeException("Could not create the test scratch directory: $scratchDirectory");
        }
        return $scratchDirectory;
    }

    public static function createTemporaryDirectory(string $prefix): string
    {
        $path = self::getScratchDirectory() . '/' . $prefix . '-' . bin2hex(random_bytes(8));
        if (!mkdir($path, 0777, true) && !is_dir($path)) {
            throw new RuntimeException("Could not create temporary directory: $path");
        }
        return $path;
    }

    /** Creates a uniquely named empty file in the user scratch directory (~/tmp). */
    public static function createTemporaryFile(string $prefix): string
    {
        $path = tempnam(self::getScratchDirectory(), $prefix);
        if ($path === false) {
            throw new RuntimeException("Could not create temporary file with prefix: $prefix");
        }
        return $path;
    }

    /** Creates a uniquely named file for a file-backed SQLite test database in ~/tmp. */
    public static function createTemporaryDatabaseFile(string $prefix): string
    {
        return self::createTemporaryFile($prefix);
    }

    /** Removes a test database file together with any SQLite sidecar files. */
    public static function removeDatabaseFiles(string $databaseFile): void
    {
        foreach ([
            $databaseFile,
            $databaseFile . '-wal',
            $databaseFile . '-shm',
            $databaseFile . '-journal',
        ] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /** Removes a directory including all nested files, symlinks and subdirectories. */
    public static function removeDirectoryRecursive(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);
        if ($entries === false) {
            throw new RuntimeException("Could not list directory: $path");
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $entryPath = $path . '/' . $entry;
            if (is_dir($entryPath) && !is_link($entryPath)) {
                self::removeDirectoryRecursive($entryPath);
            } else {
                unlink($entryPath);
            }
        }
        rmdir($path);
    }

    /**
     * Removes everything below a directory without removing the directory itself.
     * Hidden entries are preserved when requested, for example repository
     * placeholders such as .gitkeep in the runtime image directories.
     */
    public static function removeDirectoryContents(string $path, bool $preserveHidden = false): void
    {
        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);
        if ($entries === false) {
            throw new RuntimeException("Could not list directory: $path");
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if ($preserveHidden && str_starts_with($entry, '.')) {
                continue;
            }
            $entryPath = $path . '/' . $entry;
            if (is_dir($entryPath) && !is_link($entryPath)) {
                self::removeDirectoryRecursive($entryPath);
            } else {
                unlink($entryPath);
            }
        }
    }
}

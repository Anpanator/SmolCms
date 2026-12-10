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

    public static function createTemporaryDirectory(string $prefix): string
    {
        $path = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(8));
        if (!mkdir($path, 0777, true) && !is_dir($path)) {
            throw new RuntimeException("Could not create temporary directory: $path");
        }
        return $path;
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

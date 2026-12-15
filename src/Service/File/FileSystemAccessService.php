<?php

declare(strict_types=1);

namespace SmolCms\Service\File;

use InvalidArgumentException;
use RuntimeException;
use SmolCms\Exception\FileAccessException;

readonly class FileSystemAccessService
{
    private array $resolvedAllowedDirectories;

    public function __construct(string ...$allowedDirectories)
    {
        $allowedDirs = [];
        foreach ($allowedDirectories as $unresolvedAllowedDir) {
            $allowedDirs[] = realpath($unresolvedAllowedDir)
                ?: throw new RuntimeException("Allowed directory $unresolvedAllowedDir does not exist. Check config!");
        }
        $this->resolvedAllowedDirectories = $allowedDirs;
    }

    public function readFile(string $path): string
    {
        $resolvedPath = $this->resolveReadableFile($path);
        $content = $this->readFileContents($resolvedPath);
        if ($content === false) {
            throw new FileAccessException("Could not read file at path '$path'.");
        }
        return $content;
    }

    /**
     * Returns the hash of an allowed, readable regular file. A failed read throws
     * instead of returning false, so callers never receive a partial result.
     */
    public function hashFile(string $path, string $algorithm = 'sha256'): string
    {
        if (!in_array($algorithm, hash_algos(), true)) {
            throw new InvalidArgumentException("Unsupported hash algorithm '$algorithm'.");
        }
        $resolvedPath = $this->resolveReadableFile($path);
        $hash = $this->runFileOperation(static fn(): string|false => hash_file($algorithm, $resolvedPath));
        if ($hash === false) {
            throw new FileAccessException("Could not hash file at path '$path'.");
        }
        return $hash;
    }

    public function fileExists(string $path): bool
    {
        $this->assertRegularFilePath($path);
        $resolvedDir = dirname($path) |> realpath(...);
        if ($resolvedDir === false) {
            throw new FileAccessException("Could not resolve directory path '$path'.");
        }
        $this->isPathAllowed($resolvedDir) ?: $this->throwNotAllowed($path);
        $resolvedPath = realpath($path);
        if (!$resolvedPath) {
            return false;
        }
        $this->isPathAllowed($resolvedPath) ?: $this->throwNotAllowed($path);
        return is_file($resolvedPath);
    }

    /**
     * Whether any directory entry exists at the path, including directories,
     * symlinks (also dangling ones), and special files. The trailing-separator
     * form of a file path is rejected so callers cannot bypass this check while
     * a later rename/write strips the separator.
     */
    public function pathExists(string $path): bool
    {
        $this->assertRegularFilePath($path);
        $resolvedDir = dirname($path) |> realpath(...);
        if ($resolvedDir === false) {
            throw new FileAccessException("Could not resolve directory path '$path'.");
        }
        $this->isPathAllowed($resolvedDir) ?: $this->throwNotAllowed($path);
        return $this->runFileOperation(static fn(): array|false => lstat($path)) !== false;
    }

    /**
     * Whether an allowed regular file exists and is readable. A missing file
     * returns false; a path outside the allowlist throws.
     */
    public function isReadableFile(string $path): bool
    {
        $this->assertRegularFilePath($path);
        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            $resolvedDir = dirname($path) |> realpath(...);
            if ($resolvedDir === false) {
                throw new FileAccessException("Could not resolve directory path '$path'.");
            }
            $this->isPathAllowed($resolvedDir) ?: $this->throwNotAllowed($path);
            return false;
        }
        $this->isPathAllowed($resolvedPath) ?: $this->throwNotAllowed($path);
        return is_file($resolvedPath) && is_readable($resolvedPath);
    }

    public function directoryExists(string $path): bool
    {
        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            $resolvedDir = dirname($path) |> realpath(...);
            if ($resolvedDir === false) {
                throw new FileAccessException("Could not resolve directory path '$path'.");
            }
            $this->isPathAllowed($resolvedDir) ?: $this->throwNotAllowed($path);
            return false;
        }
        $this->isPathAllowed($resolvedPath) ?: $this->throwNotAllowed($path);
        return is_dir($resolvedPath);
    }

    /**
     * Whether both paths refer to the same existing allowed file, compared by
     * device and inode so hard links are detected as well.
     */
    public function isSameFile(string $firstPath, string $secondPath): bool
    {
        $this->assertRegularFilePath($firstPath);
        $this->assertRegularFilePath($secondPath);
        $resolvedFirstPath = realpath($firstPath);
        $resolvedSecondPath = realpath($secondPath);
        if ($resolvedFirstPath === false || $resolvedSecondPath === false) {
            return false;
        }
        $this->isPathAllowed($resolvedFirstPath) ?: $this->throwNotAllowed($firstPath);
        $this->isPathAllowed($resolvedSecondPath) ?: $this->throwNotAllowed($secondPath);

        $firstStat = $this->runFileOperation(static fn(): array|false => stat($resolvedFirstPath));
        $secondStat = $this->runFileOperation(static fn(): array|false => stat($resolvedSecondPath));
        if ($firstStat === false || $secondStat === false) {
            return false;
        }
        return $firstStat['dev'] === $secondStat['dev']
            && $firstStat['ino'] === $secondStat['ino'];
    }

    /**
     * Whether both file paths normalize to the same location, even when the
     * final directory entry does not exist yet.
     */
    public function isSamePath(string $firstPath, string $secondPath): bool
    {
        return $this->resolveFileTarget($firstPath)['path']
            === $this->resolveFileTarget($secondPath)['path'];
    }

    public function writeFile(string $path, string $content): void
    {
        $target = $this->resolveFileTarget($path);
        if (is_link($path)) {
            throw new FileAccessException("Refusing to write through symlink at path '$path'.");
        }
        if (
            $this->runFileOperation(static fn(): int|false => file_put_contents($target['path'], $content))
            === false
        ) {
            throw new FileAccessException("Could not write file at path '$path'.");
        }
    }

    /**
     * Creates a hard link to an allowed source, atomically failing instead of
     * replacing any existing target directory entry. The destination filesystem
     * must support hard links.
     */
    public function linkFile(string $source, string $destination): void
    {
        $resolvedSource = $this->resolveReadableFile($source);
        $target = $this->resolveFileTarget($destination);
        if (is_link($destination)) {
            throw new FileAccessException("Refusing to replace symlink at path '$destination'.");
        }
        if (!$this->runFileOperation(static fn(): bool => link($resolvedSource, $target['path']))) {
            throw new FileAccessException(
                "Could not create file at path '$destination' with a no-replace hard link; "
                . 'the target may already exist or the filesystem may not support hard links.'
            );
        }
    }

    /**
     * Ensures a directory exists directly beneath an existing allowed directory.
     * A symbolic link at the requested path is rejected.
     */
    public function ensureDirectory(string $path): void
    {
        $directoryName = basename($path);
        if ($directoryName === '' || $directoryName === '.' || $directoryName === '..') {
            throw new FileAccessException("Invalid directory path '$path'.");
        }

        if (is_link($path)) {
            throw new FileAccessException("Refusing to follow symlink at directory path '$path'.");
        }

        $existingPath = realpath($path);
        if ($existingPath !== false) {
            $this->isPathAllowed($existingPath) ?: $this->throwNotAllowed($path);
            if (!is_dir($existingPath)) {
                throw new FileAccessException("Path '$path' is not a directory.");
            }
            return;
        }

        $resolvedParent = dirname($path) |> realpath(...);
        if ($resolvedParent === false) {
            $this->ensureDirectory(dirname($path));
            $resolvedParent = dirname($path) |> realpath(...);
        }
        if ($resolvedParent === false || !is_dir($resolvedParent)) {
            throw new FileAccessException("Could not resolve parent directory for path '$path'.");
        }
        $this->isPathAllowed($resolvedParent) ?: $this->throwNotAllowed($path);
        $resolvedPath = $resolvedParent . DIRECTORY_SEPARATOR . $directoryName;

        if (!$this->runFileOperation(static fn(): bool => mkdir($resolvedPath, 0777))) {
            // Another request may have created it after the initial check.
            if (is_link($resolvedPath)) {
                throw new FileAccessException("Refusing to follow symlink at directory path '$path'.");
            }
            $existingPath = realpath($resolvedPath);
            if ($existingPath === false || !is_dir($existingPath)) {
                throw new FileAccessException("Could not create directory at path '$path'.");
            }
        }

        $resolvedPath = realpath($resolvedPath);
        if ($resolvedPath === false) {
            throw new FileAccessException("Could not resolve directory path '$path'.");
        }
        $this->isPathAllowed($resolvedPath) ?: $this->throwNotAllowed($path);
        if (!is_dir($resolvedPath)) {
            throw new FileAccessException("Path '$path' is not a directory.");
        }
    }

    /**
     * Moves a regular file between allowed paths, replacing an existing regular
     * destination file. Both paths are checked against the same directory
     * allowlist, and symbolic links are rejected on either side. rename() is
     * atomic when source and destination are on the same filesystem.
     */
    public function moveFile(string $source, string $destination): void
    {
        $this->assertRegularFilePath($source);
        $this->assertRegularFilePath($destination);
        $resolvedSource = realpath($source);
        if ($resolvedSource === false || !is_file($resolvedSource)) {
            throw new FileAccessException("File at path '$source' does not exist.");
        }
        if (is_link($source)) {
            throw new FileAccessException("Refusing to move through symlink at path '$source'.");
        }
        $this->isPathAllowed($resolvedSource) ?: $this->throwNotAllowed($source);

        $target = $this->resolveFileTarget($destination);
        if (is_link($destination)) {
            throw new FileAccessException("Refusing to replace symlink at path '$destination'.");
        }
        if (!$this->runFileOperation(static fn(): bool => rename($resolvedSource, $target['path']))) {
            throw new FileAccessException("Could not move file from '$source' to '$destination'.");
        }
    }

    public function deleteFile(string $path): void
    {
        $this->assertRegularFilePath($path);
        if (is_link($path)) {
            throw new FileAccessException("Refusing to delete through symlink at path '$path'.");
        }
        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            throw new FileAccessException("File at path '$path' does not exist.");
        }
        $this->isPathAllowed($resolvedPath) ?: $this->throwNotAllowed($path);
        if (!$this->runFileOperation(static fn(): bool => unlink($resolvedPath))) {
            throw new FileAccessException("Could not delete file at path '$path'.");
        }
    }

    /**
     * Whether the path currently names a real directory entry, without following
     * a final symlink. Missing entries and symlinks to directories return false.
     */
    public function isDirectoryEntry(string $path): bool
    {
        $this->assertRegularFilePath($path);
        $resolvedDir = dirname($path) |> realpath(...);
        if ($resolvedDir === false) {
            throw new FileAccessException("Could not resolve directory path '$path'.");
        }
        $this->isPathAllowed($resolvedDir) ?: $this->throwNotAllowed($path);

        $stat = $this->runFileOperation(static fn(): array|false => lstat($path));
        return $stat !== false && ($stat['mode'] & 0170000) === 0040000;
    }

    /**
     * Deletes a non-directory directory entry when it exists, including symlinks
     * and special files. The entry itself is unlinked and a symlink target is
     * never followed. A real directory is refused.
     */
    public function deleteFileEntryIfExists(string $path): bool
    {
        $this->assertRegularFilePath($path);
        $resolvedDir = dirname($path) |> realpath(...);
        if ($resolvedDir === false) {
            throw new FileAccessException("Could not resolve directory path '$path'.");
        }
        $this->isPathAllowed($resolvedDir) ?: $this->throwNotAllowed($path);

        $stat = $this->runFileOperation(static fn(): array|false => lstat($path));
        if ($stat === false) {
            return false;
        }
        if (($stat['mode'] & 0170000) === 0040000) {
            throw new FileAccessException("Refusing to delete directory at path '$path'.");
        }

        $entryPath = $resolvedDir . DIRECTORY_SEPARATOR . basename($path);
        if (!$this->runFileOperation(static fn(): bool => unlink($entryPath))) {
            throw new FileAccessException("Could not delete file entry at path '$path'.");
        }
        return true;
    }

    /**
     * Deletes an allowed regular file when it exists. Returns false for a missing
     * file or a symlink, so cleanup paths do not need a separate existence check.
     */
    public function deleteFileIfExists(string $path): bool
    {
        $this->assertRegularFilePath($path);
        if (is_link($path)) {
            $resolvedDir = dirname($path) |> realpath(...);
            if ($resolvedDir === false) {
                throw new FileAccessException("Could not resolve directory path '$path'.");
            }
            $this->isPathAllowed($resolvedDir) ?: $this->throwNotAllowed($path);
            return false;
        }
        if (!$this->fileExists($path)) {
            return false;
        }
        $this->deleteFile($path);
        return true;
    }

    /**
     * Acquires a non-blocking exclusive lock on an allowed lock file, creating it
     * when necessary. Returns null when another process already holds the lock.
     */
    public function acquireLock(string $path): ?FileLock
    {
        $target = $this->resolveFileTarget($path);
        if (is_link($path)) {
            throw new FileAccessException("Refusing to open lock file through symlink at path '$path'.");
        }
        if ($target['exists'] && !is_file($target['path'])) {
            throw new FileAccessException("Lock path '$path' is not a regular file.");
        }

        $handle = $this->runFileOperation(static fn(): mixed => fopen($target['path'], 'c'));
        if (!is_resource($handle)) {
            throw new FileAccessException("Could not open lock file at path '$path'.");
        }
        if (!$this->runFileOperation(static fn(): bool => flock($handle, LOCK_EX | LOCK_NB))) {
            $this->runFileOperation(static fn(): bool => fclose($handle));
            return null;
        }
        return new FileLock($handle);
    }

    /**
     * @param string $path
     * @return array The regular files in the directory; symbolic links are excluded.
     */
    public function listFiles(string $path): array
    {
        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            throw new FileAccessException("Could not list files at path '$path'.");
        }
        $this->isPathAllowed($resolvedPath) ?: $this->throwNotAllowed($path);
        if (!is_dir($resolvedPath)) {
            throw new FileAccessException("'$path' is not a directory.");
        }
        $files = scandir($resolvedPath, SCANDIR_SORT_ASCENDING);
        if ($files === false) {
            throw new FileAccessException("Could not list files at path '$path'.");
        }
        $resultFiles = [];
        foreach ($files as $file) {
            $filePath = "$resolvedPath/$file";
            if (is_link($filePath)) {
                continue;
            }
            $normalizedFile = realpath($filePath);

            if ($normalizedFile === false) {
                continue;
            }
            if (!$this->isPathAllowed($normalizedFile) || !is_file($normalizedFile)) {
                continue;
            }
            $resultFiles[] = $file;
        }
        return $resultFiles;
    }

    /**
     * @param string $path
     * @return array The immediate subdirectories in the directory; symbolic links are excluded.
     */
    public function listDirectories(string $path): array
    {
        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            throw new FileAccessException("Could not list directories at path '$path'.");
        }
        $this->isPathAllowed($resolvedPath) ?: $this->throwNotAllowed($path);
        if (!is_dir($resolvedPath)) {
            throw new FileAccessException("'$path' is not a directory.");
        }
        $directories = scandir($resolvedPath, SCANDIR_SORT_ASCENDING);
        if ($directories === false) {
            throw new FileAccessException("Could not list directories at path '$path'.");
        }
        $resultDirectories = [];
        foreach ($directories as $directory) {
            if ($directory === '.' || $directory === '..') {
                continue;
            }
            $directoryPath = "$resolvedPath/$directory";
            if (is_link($directoryPath)) {
                continue;
            }
            $normalizedDirectory = realpath($directoryPath);
            if ($normalizedDirectory === false) {
                continue;
            }
            if (!$this->isPathAllowed($normalizedDirectory) || !is_dir($normalizedDirectory)) {
                continue;
            }
            $resultDirectories[] = $directory;
        }
        return $resultDirectories;
    }

    public function isPathAllowed(string $path): bool
    {
        $normalizedPath = realpath($path);
        if (!$normalizedPath) {
            throw new FileAccessException("Could not resolve path '$path'.");
        }
        return array_any(
            $this->resolvedAllowedDirectories,
            fn($allowedDir) => $normalizedPath === $allowedDir
                || str_starts_with($normalizedPath, $allowedDir . DIRECTORY_SEPARATOR)
        );
    }

    /**
     * Header-only/streamed read seam so tests can exercise the false-result path
     * without racing the filesystem between the readability check and the read.
     *
     * @return string|false
     */
    protected function readFileContents(string $resolvedPath): string|false
    {
        return $this->runFileOperation(static fn(): string|false => file_get_contents($resolvedPath));
    }

    private function resolveReadableFile(string $path): string
    {
        $this->assertRegularFilePath($path);
        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            throw new FileAccessException("Could not read file at path '$path'.");
        }
        $this->isPathAllowed($resolvedPath) ?: $this->throwNotAllowed($path);
        if (!is_file($resolvedPath) || !is_readable($resolvedPath)) {
            throw new FileAccessException("Could not read file at path '$path'.");
        }
        return $resolvedPath;
    }

    /**
     * Resolves the path that a create/write/rename would target. Trailing
     * separators are rejected, the parent directory is allowlist-checked, and
     * an existing final entry is resolved and checked as well.
     *
     * @return array{path: string, exists: bool}
     */
    private function resolveFileTarget(string $path): array
    {
        $this->assertRegularFilePath($path);
        $resolvedDir = dirname($path) |> realpath(...);
        if ($resolvedDir === false) {
            throw new FileAccessException("Could not resolve directory for path '$path'.");
        }
        $this->isPathAllowed($resolvedDir) ?: $this->throwNotAllowed($path);

        $resolvedPath = realpath($path);
        if ($resolvedPath !== false) {
            $this->isPathAllowed($resolvedPath) ?: $this->throwNotAllowed($path);
            return ['path' => $resolvedPath, 'exists' => true];
        }
        return [
            'path' => $resolvedDir . DIRECTORY_SEPARATOR . basename($path),
            'exists' => false,
        ];
    }

    private function assertRegularFilePath(string $path): void
    {
        if ($path === '' || str_ends_with($path, '/') || str_ends_with($path, '\\')) {
            throw new FileAccessException("Invalid file path '$path'.");
        }
        $filename = basename($path);
        if ($filename === '' || $filename === '.' || $filename === '..') {
            throw new FileAccessException("Invalid file path '$path'.");
        }
    }

    /**
     * Runs a PHP filesystem function with its warning handler disabled and lets
     * the caller turn a false result into a domain-specific FileAccessException.
     */
    private function runFileOperation(callable $operation): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    private function throwNotAllowed(string $path): never
    {
        throw new FileAccessException("Access to path '$path' is not allowed.");
    }
}

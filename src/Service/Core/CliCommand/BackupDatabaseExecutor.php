<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use PDO;
use RuntimeException;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\File\FileSystemAccessService;

/**
 * Creates a consistent SQLite snapshot while the application is running.
 * VACUUM INTO uses SQLite's online backup path, so it is safe against a live
 * writer and produces a compact standalone database file. The snapshot is
 * written to an allowed temporary path and hard-linked into place, so a failed
 * backup never leaves a partial target file and an existing target is never
 * replaced.
 */
final readonly class BackupDatabaseExecutor implements CliCommandExecutor
{
    public function __construct(
        private PDO                     $pdo,
        private string                  $databaseFile,
        private FileSystemAccessService $fileSystemAccessService,
    ) {
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::BACKUP;
    }

    public function helptext(): string
    {
        return 'Write a consistent SQLite backup. Usage: --backup [<file>]';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $path = $arguments[0] ?? $this->defaultBackupPath();
        if (!is_string($path) || $path === '') {
            echo "Usage: --backup [<file>]\n";
            return;
        }

        $directory = dirname($path);
        if (!$this->fileSystemAccessService->directoryExists($directory)) {
            throw new RuntimeException("Backup directory does not exist: $directory");
        }
        foreach ([$this->databaseFile, $this->databaseFile . '-wal', $this->databaseFile . '-shm'] as $livePath) {
            if ($this->fileSystemAccessService->isSamePath($path, $livePath)) {
                throw new RuntimeException("Backup target must not be the live database or a sidecar: $path");
            }
        }
        if ($this->fileSystemAccessService->pathExists($path)) {
            throw new RuntimeException("Backup target already exists: $path");
        }

        $temporaryPath = $directory . '/.smolcms-backup-' . bin2hex(random_bytes(8)) . '.sq3';
        if ($this->fileSystemAccessService->pathExists($temporaryPath)) {
            throw new RuntimeException("Temporary backup path already exists: $temporaryPath");
        }

        try {
            $result = $this->pdo->exec('VACUUM INTO ' . $this->pdo->quote($temporaryPath));
            if ($result === false || !$this->fileSystemAccessService->fileExists($temporaryPath)) {
                $errorInfo = $this->pdo->errorInfo();
                throw new RuntimeException('Backup failed: ' . ($errorInfo[2] ?? 'unknown error'));
            }
            // link() creates the final directory entry atomically and fails
            // instead of replacing anything that appeared after the precheck.
            $this->fileSystemAccessService->linkFile($temporaryPath, $path);
        } finally {
            $this->fileSystemAccessService->deleteFileIfExists($temporaryPath);
        }

        echo "Backup written to: $path\n";
    }

    private function defaultBackupPath(): string
    {
        return dirname($this->databaseFile) . '/smolcms-backup-' . date('Ymd-His') . '.sq3';
    }
}

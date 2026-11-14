<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use PDO;
use RuntimeException;
use SmolCms\Data\Constant\CliCommandFlag;

/**
 * Creates a consistent SQLite snapshot while the application is running.
 * VACUUM INTO uses SQLite's online backup path, so it is safe against a live
 * writer and produces a compact standalone database file.
 */
final readonly class BackupDatabaseExecutor implements CliCommandExecutor
{
    public function __construct(
        private PDO    $pdo,
        private string $databaseFile,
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
        if (!is_dir($directory)) {
            throw new RuntimeException("Backup directory does not exist: $directory");
        }
        if (file_exists($path)) {
            throw new RuntimeException("Backup target already exists: $path");
        }

        $result = $this->pdo->exec('VACUUM INTO ' . $this->pdo->quote($path));
        if ($result === false || !is_file($path)) {
            $errorInfo = $this->pdo->errorInfo();
            throw new RuntimeException('Backup failed: ' . ($errorInfo[2] ?? 'unknown error'));
        }

        echo "Backup written to: $path\n";
    }

    private function defaultBackupPath(): string
    {
        return dirname($this->databaseFile) . '/smolcms-backup-' . date('Ymd-His') . '.sq3';
    }
}

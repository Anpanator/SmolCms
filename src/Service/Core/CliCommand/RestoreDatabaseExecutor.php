<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use PDO;
use PDOException;
use RuntimeException;
use SmolCms\Data\Constant\CliCommandFlag;

/**
 * Replaces the live SQLite file with a validated backup. Restoration is an
 * offline operation: stop the application and worker first, then run this
 * command. The previous file is replaced atomically by renaming the validated
 * snapshot over it.
 */
final readonly class RestoreDatabaseExecutor implements CliCommandExecutor
{
    public function __construct(
        private string $databaseFile,
    ) {
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::RESTORE;
    }

    public function helptext(): string
    {
        return 'Replace the database with a validated backup file. Usage: --restore <file>';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $sourcePath = $arguments[0] ?? null;
        if (!is_string($sourcePath) || $sourcePath === '') {
            echo "Usage: --restore <file>\n";
            return;
        }
        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new RuntimeException("Backup file is not readable: $sourcePath");
        }
        if (realpath($sourcePath) === realpath($this->databaseFile)) {
            throw new RuntimeException('The backup file and the live database are the same file.');
        }

        $directory = dirname($this->databaseFile);
        if (!is_dir($directory)) {
            throw new RuntimeException("Database directory does not exist: $directory");
        }

        $temporaryPath = $directory . '/.smolcms-restore-' . bin2hex(random_bytes(8)) . '.sq3';
        if (file_exists($temporaryPath)) {
            throw new RuntimeException("Temporary restore path already exists: $temporaryPath");
        }

        try {
            $this->exportValidatedSnapshot($sourcePath, $temporaryPath);
            $this->checkpointAndRemoveSidecars($this->databaseFile);
            if (!rename($temporaryPath, $this->databaseFile)) {
                throw new RuntimeException("Could not replace database with restored snapshot: {$this->databaseFile}");
            }
        } finally {
            if (file_exists($temporaryPath)) {
                unlink($temporaryPath);
            }
        }

        echo "Restored database from: $sourcePath\n";
    }

    private function exportValidatedSnapshot(string $sourcePath, string $temporaryPath): void
    {
        try {
            $source = new PDO('sqlite:' . $sourcePath);
            $integrityStatement = $source->query('PRAGMA integrity_check');
            if ($integrityStatement === false) {
                throw new RuntimeException("Could not run SQLite integrity check: $sourcePath");
            }
            $integrity = $integrityStatement->fetchColumn();
            $integrityStatement->closeCursor();
            if ($integrity !== 'ok') {
                throw new RuntimeException("Backup failed SQLite integrity check: $sourcePath");
            }
            // VACUUM INTO also checkpoints a WAL-mode source into one file.
            $result = $source->exec('VACUUM INTO ' . $source->quote($temporaryPath));
            if ($result === false) {
                $errorInfo = $source->errorInfo();
                throw new RuntimeException('Could not snapshot backup: ' . ($errorInfo[2] ?? 'unknown error'));
            }
        } catch (PDOException $exception) {
            throw new RuntimeException("Backup is not a valid SQLite database: $sourcePath", 0, $exception);
        }

        if (!is_file($temporaryPath)) {
            throw new RuntimeException('Restore snapshot was not created.');
        }
    }

    private function checkpointAndRemoveSidecars(string $databaseFile): void
    {
        if (is_file($databaseFile)) {
            $target = null;
            try {
                $target = new PDO('sqlite:' . $databaseFile);
                $target->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            } catch (PDOException) {
                // A damaged live database must not prevent restoring a valid backup.
            } finally {
                unset($target);
            }
        }

        foreach ([$databaseFile . '-wal', $databaseFile . '-shm'] as $sidecar) {
            if (is_file($sidecar)) {
                unlink($sidecar);
            }
        }
    }
}

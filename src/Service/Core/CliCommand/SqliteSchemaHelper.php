<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use PDO;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\File\FileSystemAccessService;

/**
 * Shared SQLite schema and migration-file helpers for the DDL executors.
 */
final class SqliteSchemaHelper
{
    private function __construct()
    {
    }

    /**
     * Disables SQLite foreign-key checks for schema changes and reports the
     * previous state. SQLite ignores the pragma inside an open transaction.
     */
    public static function disableForeignKeys(PDO $pdo): bool
    {
        $statement = $pdo->query('PRAGMA foreign_keys');
        $enabled = (int)$statement->fetchColumn() === 1;
        if ($enabled && !$pdo->inTransaction()) {
            $pdo->exec('PRAGMA foreign_keys = OFF');
        }
        return $enabled;
    }

    /**
     * Restores previously enabled foreign-key checks unless a transaction is
     * still open.
     */
    public static function restoreForeignKeys(PDO $pdo, bool $wereEnabled): void
    {
        if ($wereEnabled && !$pdo->inTransaction()) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    /**
     * Lists the sorted .sql migration filenames in the directory.
     *
     * @return list<string>
     * @throws FileAccessException
     */
    public static function migrationFilenames(
        FileSystemAccessService $fileSystemAccessService,
        string $migrationDir,
    ): array {
        $filenames = [];
        foreach ($fileSystemAccessService->listFiles($migrationDir) as $filename) {
            if (str_ends_with($filename, '.sql')) {
                $filenames[] = $filename;
            }
        }
        sort($filenames);
        return $filenames;
    }

    /**
     * Reads migration contents keyed by filename, preserving the supplied order.
     *
     * @param list<string> $filenames
     * @return array<string, string>
     */
    public static function readMigrationFiles(
        FileSystemAccessService $fileSystemAccessService,
        string $migrationDir,
        array $filenames,
    ): array {
        $contents = [];
        foreach ($filenames as $filename) {
            $contents[$filename] = $fileSystemAccessService->readFile($migrationDir . '/' . $filename);
        }
        return $contents;
    }

    /**
     * Computes SHA-256 checksums for migration contents keyed by filename.
     *
     * @param array<string, string> $contentsByFilename
     * @return array<string, string>
     */
    public static function checksumsByFilename(array $contentsByFilename): array
    {
        return $contentsByFilename |> array_map(hash('sha256', ?), ?);
    }
}

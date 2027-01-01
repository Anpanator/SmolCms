<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use PDO;
use RuntimeException;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\DB\SqlHelper;
use SmolCms\Service\File\FileSystemAccessService;
use Throwable;

/**
 * Applies pending migration files and maintains the migration ledger.
 *
 * Applied files are checksum-protected: an existing ledger row without a
 * checksum is backfilled once from the current file, and later changes to an
 * applied file abort the run. New migration files run in filename order inside
 * a transaction unless the file manages its own transaction.
 */
final class MigrationsExecutor implements CliCommandExecutor
{
    use ConfirmationPromptTrait;

    public function __construct(
        private readonly string $migrationDir,
        private readonly PDO $pdo,
        private readonly FileSystemAccessService $fileSystemAccessService,
    ) {
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::MIGRATIONS;
    }

    public function helptext(): string
    {
        return 'Execute pending database migration files from ' . $this->migrationDir;
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        try {
            $filenames = SqliteSchemaHelper::migrationFilenames(
                $this->fileSystemAccessService,
                $this->migrationDir,
            );
        } catch (FileAccessException) {
            echo "Migration directory not found: {$this->migrationDir}" . PHP_EOL;
            return;
        }
        if ($filenames === []) {
            echo "No migration files found.\n";
            return;
        }

        $this->ensureLedger();
        $executed = $this->getExecutedMigrations();
        $contents = SqliteSchemaHelper::readMigrationFiles(
            $this->fileSystemAccessService,
            $this->migrationDir,
            $filenames,
        );
        $checksums = SqliteSchemaHelper::checksumsByFilename($contents);
        $this->backfillLegacyChecksums($checksums, $executed);
        $this->assertAppliedChecksumsUnchanged($checksums, $executed);

        $pending = [];
        foreach ($filenames as $filename) {
            if (array_key_exists($filename, $executed)) {
                continue;
            }
            if (trim($contents[$filename]) === '') {
                echo "Skipping empty migration: $filename\n";
                continue;
            }

            $pending[] = $filename;
        }

        if ($pending === []) {
            echo "All migrations have already been executed.\n";
            return;
        }

        if (!$noconfirm) {
            echo "The following migrations will be executed:\n";
            foreach ($pending as $filename) {
                echo '  ' . $filename . "\n";
            }
            if (!$this->confirm('Proceed? [y/N] ')) {
                echo "Aborted.\n";
                return;
            }
        }

        $foreignKeysWereEnabled = SqliteSchemaHelper::disableForeignKeys($this->pdo);
        try {
            foreach ($pending as $filename) {
                $this->applyMigration($filename, $contents[$filename], $checksums[$filename]);
            }
        } finally {
            SqliteSchemaHelper::restoreForeignKeys($this->pdo, $foreignKeysWereEnabled);
        }

        echo "Migrations complete.\n";
    }

    private function ensureLedger(): void
    {
        if (!$this->tableExists('migration')) {
            throw new RuntimeException('Database is not initialized. Run --init-db first.');
        }
        if (!$this->columnExists('migration', 'checksum')) {
            $this->pdo->exec('ALTER TABLE migration ADD COLUMN checksum VARCHAR(64) NULL');
        }
    }

    /**
     * @return array<string, string|null>
     */
    private function getExecutedMigrations(): array
    {
        $stmt = $this->pdo->query('SELECT filename, checksum FROM migration');
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string)$row['filename']] = $row['checksum'] === null ? null : (string)$row['checksum'];
        }
        return $result;
    }

    /**
     * Old ledgers have no checksums. Backfill them from the current file content
     * once, then treat any later change as a checksum mismatch.
     *
     * @param array<string, string> $checksums
     * @param array<string, string|null> $executed
     */
    private function backfillLegacyChecksums(array $checksums, array &$executed): void
    {
        $update = $this->pdo->prepare('UPDATE migration SET checksum = :checksum WHERE filename = :filename');
        foreach ($executed as $filename => $checksum) {
            if ($checksum !== null || !isset($checksums[$filename])) {
                continue;
            }
            $update->execute(['checksum' => $checksums[$filename], 'filename' => $filename]);
            $executed[$filename] = $checksums[$filename];
        }
    }

    /**
     * @param array<string, string> $checksums
     * @param array<string, string|null> $executed
     */
    private function assertAppliedChecksumsUnchanged(array $checksums, array $executed): void
    {
        foreach ($executed as $filename => $checksum) {
            if ($checksum === null || !isset($checksums[$filename])) {
                continue;
            }
            if (!hash_equals($checksum, $checksums[$filename])) {
                throw new RuntimeException(
                    "Applied migration changed: $filename. Refusing to run; restore the original file "
                    . 'or restore a database backup before updating the ledger.'
                );
            }
        }
    }

    private function applyMigration(string $filename, string $sql, string $checksum): void
    {
        $ownsTransaction = !$this->hasOwnTransaction($sql) && !$this->pdo->inTransaction();

        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $result = $this->pdo->exec($sql);
            if ($result === false) {
                $errorInfo = $this->pdo->errorInfo();
                throw new RuntimeException($errorInfo[2] ?? 'Database execution failed.');
            }
            if (!$ownsTransaction && $this->pdo->inTransaction()) {
                throw new RuntimeException('Migration left a transaction open without committing it.');
            }
            $this->recordMigration($filename, $checksum);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            echo "Executed migration: $filename\n";
        } catch (Throwable $throwable) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw new RuntimeException(
                "Failed to execute migration $filename: " . $throwable->getMessage(),
                0,
                $throwable,
            );
        }
    }

    /**
     * Some migrations own an explicit BEGIN/COMMIT pair. The runner must not wrap
     * them again or SQLite rejects the nested transaction.
     */
    private function hasOwnTransaction(string $sql): bool
    {
        $withoutComments = preg_replace('/--[^\r\n]*/', '', $sql) ?? $sql;
        return preg_match('/\b(?:BEGIN(?:\s+(?:DEFERRED|IMMEDIATE|EXCLUSIVE))?\s+TRANSACTION|COMMIT|ROLLBACK)\b/i',
                $withoutComments) === 1;
    }

    private function tableExists(string $table): bool
    {
        $statement = $this->pdo->prepare(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name"
        );
        $statement->execute(['name' => $table]);
        return $statement->fetchColumn() !== false;
    }

    private function columnExists(string $table, string $column): bool
    {
        if (!$this->tableExists($table)) {
            return false;
        }
        $statement = $this->pdo->query('PRAGMA table_info(' . SqlHelper::quoteIdentifier($table) . ')');
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (($row['name'] ?? null) === $column) {
                return true;
            }
        }
        return false;
    }

    private function recordMigration(string $filename, string $checksum): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO migration (filename, checksum) VALUES (:filename, :checksum)');
        $stmt->execute(['filename' => $filename, 'checksum' => $checksum]);
    }
}

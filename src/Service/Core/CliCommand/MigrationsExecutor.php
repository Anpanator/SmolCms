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
final readonly class MigrationsExecutor implements CliCommandExecutor
{
    public function __construct(
        private string                  $migrationDir,
        private PDO                     $pdo,
        private FileSystemAccessService $fileSystemAccessService,
    )
    {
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
        $files = $this->findMigrationFiles();
        if ($files === null) {
            return;
        }
        if ($files === []) {
            echo "No migration files found.\n";
            return;
        }

        $this->ensureLedger();
        $executed = $this->getExecutedMigrations();
        $this->backfillLegacyChecksums($files, $executed);
        $this->assertAppliedChecksumsUnchanged($files, $executed);

        $pending = [];
        foreach ($files as $file) {
            $filename = basename($file);
            if (array_key_exists($filename, $executed)) {
                continue;
            }

            $sql = $this->fileSystemAccessService->readFile($file);
            if (trim($sql) === '') {
                echo "Skipping empty migration: $filename\n";
                continue;
            }

            $pending[] = $file;
        }

        if ($pending === []) {
            echo "All migrations have already been executed.\n";
            return;
        }

        if (!$noconfirm) {
            echo "The following migrations will be executed:\n";
            foreach ($pending as $file) {
                echo '  ' . basename($file) . "\n";
            }
            echo "Proceed? [y/N] ";
            $input = trim((string)fgets(STDIN));
            if (strtolower($input) !== 'y') {
                echo "Aborted.\n";
                return;
            }
        }

        $foreignKeysWereEnabled = $this->disableForeignKeysForMigrations();
        try {
            foreach ($pending as $file) {
                $this->applyMigration($file);
            }
        } finally {
            $this->restoreForeignKeys($foreignKeysWereEnabled);
        }

        echo "Migrations complete.\n";
    }

    /**
     * @return list<string>|null Null means the migration directory is missing.
     */
    private function findMigrationFiles(): ?array
    {
        try {
            $migrationFiles = $this->fileSystemAccessService->listFiles($this->migrationDir);
        } catch (FileAccessException) {
            echo "Migration directory not found: {$this->migrationDir}" . PHP_EOL;
            return null;
        }

        $files = [];
        foreach ($migrationFiles as $file) {
            if (str_ends_with($file, '.sql')) {
                $files[] = $this->migrationDir . '/' . $file;
            }
        }
        sort($files);
        return $files;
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
     * @param list<string> $files
     * @param array<string, string|null> $executed
     */
    private function backfillLegacyChecksums(array $files, array &$executed): void
    {
        $checksums = $this->checksumsByFilename($files);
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
     * @param list<string> $files
     * @param array<string, string|null> $executed
     */
    private function assertAppliedChecksumsUnchanged(array $files, array $executed): void
    {
        $checksums = $this->checksumsByFilename($files);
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

    /**
     * @param list<string> $files
     * @return array<string, string>
     */
    private function checksumsByFilename(array $files): array
    {
        $checksums = [];
        foreach ($files as $file) {
            $checksums[basename($file)] = hash('sha256', $this->fileSystemAccessService->readFile($file));
        }
        return $checksums;
    }

    private function applyMigration(string $file): void
    {
        $filename = basename($file);
        $sql = $this->fileSystemAccessService->readFile($file);
        $checksum = hash('sha256', $sql);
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

    private function disableForeignKeysForMigrations(): bool
    {
        $statement = $this->pdo->query('PRAGMA foreign_keys');
        $enabled = (int)$statement->fetchColumn() === 1;
        if ($enabled && !$this->pdo->inTransaction()) {
            $this->pdo->exec('PRAGMA foreign_keys = OFF');
        }
        return $enabled;
    }

    private function restoreForeignKeys(bool $wereEnabled): void
    {
        if ($wereEnabled && !$this->pdo->inTransaction()) {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    private function recordMigration(string $filename, string $checksum): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO migration (filename, checksum) VALUES (:filename, :checksum)');
        $stmt->execute(['filename' => $filename, 'checksum' => $checksum]);
    }
}

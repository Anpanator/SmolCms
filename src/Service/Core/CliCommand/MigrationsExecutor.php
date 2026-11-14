<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use PDO;
use RuntimeException;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\File\FileSystemAccessService;
use Throwable;

/**
 * Applies pending migrations and maintains the migration ledger.
 *
 * The legacy baseline manifest lists the migrations that old flat-schema
 * databases already contain. Baseline entries may declare machine-readable
 * effects as `-- effect: <type>:<value>` header comments; if every declared
 * effect is present, a missing legacy ledger row is repaired without replaying
 * its DDL (notably migration 7). Files outside that manifest always run when
 * they are not in the ledger, so new migrations still reach existing
 * databases.
 */
final readonly class MigrationsExecutor implements CliCommandExecutor
{
    private const string EFFECT_TABLE = 'table';
    private const string EFFECT_COLUMN = 'column';
    private const string EFFECT_INDEX = 'index';
    private const string EFFECT_ABSENT_TABLE = 'absent-table';
    private const string EFFECT_FOREIGN_KEYS = 'foreign-keys';

    public function __construct(
        private string                   $migrationDir,
        private PDO                      $pdo,
        private FileSystemAccessService  $fileSystemAccessService,
        private string                   $baselineFile = MIGRATION_BASELINE_FILE,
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

        // Only the known legacy baseline is eligible for effect-based repair.
        // A genuinely new migration must run on an existing database even when
        // its effect happens to be present, so it cannot silently become a
        // baseline entry.
        $legacyBaseline = array_fill_keys($this->readBaselineManifest(), true);

        $pending = [];
        $skipped = [];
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

            if (isset($legacyBaseline[$filename]) && $this->effectsSatisfied($sql)) {
                $this->recordMigration($filename, hash('sha256', $sql));
                $skipped[] = $filename;
                continue;
            }

            $pending[] = $file;
        }

        foreach ($skipped as $filename) {
            echo "Skipped migration (effects already present): $filename\n";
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
     * Explicit repair for a deployed database whose ledger predates the flat
     * schema baseline. Records every baseline migration with its checksum
     * without executing DDL.
     */
    public function baseline(): void
    {
        $this->ensureLedger();
        if (!$this->hasBaselineEffects()) {
            throw new RuntimeException(
                'Refusing to baseline: the schema does not contain the baseline effects '
                . '(user_tag_usage and image.deleted_at). Run --migrations instead.'
            );
        }

        $executed = $this->getExecutedMigrations();
        $recorded = 0;
        foreach ($this->readBaselineManifest() as $filename) {
            if (array_key_exists($filename, $executed)) {
                continue;
            }

            $path = $this->migrationDir . '/' . $filename;
            if (!$this->fileSystemAccessService->fileExists($path)) {
                throw new RuntimeException("Baseline migration file is missing: $filename");
            }
            $sql = $this->fileSystemAccessService->readFile($path);
            if ($this->migrationEffects($sql) !== [] && !$this->effectsSatisfied($sql)) {
                echo "Deferring baseline migration (effect not present): $filename\n";
                continue;
            }
            $this->recordMigration($filename, hash('sha256', $sql));
            $recorded++;
        }

        echo "Recorded $recorded baseline migration(s).\n";
    }

    /**
     * @return list<string>
     */
    private function readBaselineManifest(): array
    {
        if (!$this->fileSystemAccessService->fileExists($this->baselineFile)) {
            throw new RuntimeException("Migration baseline file is missing: {$this->baselineFile}");
        }

        $lines = preg_split('/\R/', $this->fileSystemAccessService->readFile($this->baselineFile));
        if ($lines === false) {
            throw new RuntimeException("Could not parse migration baseline file: {$this->baselineFile}");
        }

        $filenames = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $filenames[] = $line;
        }
        return $filenames;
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
     * Migration 7 owns an explicit BEGIN/COMMIT pair. The runner must not wrap
     * it again or SQLite rejects the nested transaction.
     */
    private function hasOwnTransaction(string $sql): bool
    {
        $withoutComments = preg_replace('/--[^\r\n]*/', '', $sql) ?? $sql;
        return preg_match('/\b(?:BEGIN(?:\s+(?:DEFERRED|IMMEDIATE|EXCLUSIVE))?\s+TRANSACTION|COMMIT|ROLLBACK)\b/i',
                $withoutComments) === 1;
    }

    /**
     * @return array<string, true>
     */
    private function migrationEffects(string $sql): array
    {
        preg_match_all('/^--\s*effect:\s*(\S+)\s*$/mi', $sql, $matches);
        $effects = [];
        foreach ($matches[1] ?? [] as $effect) {
            $effects[(string)$effect] = true;
        }
        return $effects;
    }

    private function effectsSatisfied(string $sql): bool
    {
        $effects = $this->migrationEffects($sql);
        if ($effects === []) {
            return false;
        }

        foreach (array_keys($effects) as $effect) {
            if (!$this->effectSatisfied($effect)) {
                return false;
            }
        }
        return true;
    }

    private function effectSatisfied(string $effect): bool
    {
        [$type, $value] = array_pad(explode(':', $effect, 2), 2, null);
        if ($value === null || $value === '') {
            return false;
        }

        return match ($type) {
            self::EFFECT_TABLE => $this->tableExists($value),
            self::EFFECT_COLUMN => $this->columnEffectSatisfied($value),
            self::EFFECT_INDEX => $this->indexExists($value),
            self::EFFECT_ABSENT_TABLE => !$this->tableExists($value),
            self::EFFECT_FOREIGN_KEYS => $this->foreignKeysExist($value),
            default => false,
        };
    }

    private function columnEffectSatisfied(string $value): bool
    {
        $parts = explode('.', $value, 2);
        if (count($parts) !== 2) {
            return false;
        }
        return $this->columnExists($parts[0], $parts[1]);
    }

    private function foreignKeysExist(string $tables): bool
    {
        foreach (explode(',', $tables) as $table) {
            $table = trim($table);
            if ($table === '' || !$this->tableExists($table)) {
                return false;
            }
            $statement = $this->pdo->query('PRAGMA foreign_key_list(' . $this->quoteIdentifier($table) . ')');
            if ($statement->fetchAll(PDO::FETCH_ASSOC) === []) {
                return false;
            }
        }
        return true;
    }

    private function hasBaselineEffects(): bool
    {
        return $this->tableExists('user_tag_usage') && $this->columnExists('image', 'deleted_at');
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
        $statement = $this->pdo->query('PRAGMA table_info(' . $this->quoteIdentifier($table) . ')');
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (($row['name'] ?? null) === $column) {
                return true;
            }
        }
        return false;
    }

    private function indexExists(string $index): bool
    {
        $statement = $this->pdo->prepare(
            "SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = :name"
        );
        $statement->execute(['name' => $index]);
        return $statement->fetchColumn() !== false;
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

    private function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}

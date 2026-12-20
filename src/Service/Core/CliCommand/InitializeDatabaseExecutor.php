<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use Closure;
use PDO;
use RuntimeException;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\DB\SqlHelper;
use SmolCms\Service\File\FileSystemAccessService;
use Throwable;

final class InitializeDatabaseExecutor implements CliCommandExecutor
{
    private Closure $confirmationInputReader;

    public function __construct(
        private readonly PDO                     $pdo,
        private readonly FileSystemAccessService $fileSystemAccessService,
    )
    {
        $this->confirmationInputReader = static fn(): string|false => fgets(STDIN);
    }

    /** Injects confirmation input for destructive-reset tests. */
    public function setConfirmationInputReader(Closure $confirmationInputReader): void
    {
        $this->confirmationInputReader = $confirmationInputReader;
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::INIT_DB;
    }

    public function helptext(): string
    {
        return 'Initialize an empty database; imports private/init/import_tags.sql by default. '
            . 'Pass --reset to drop and recreate existing tables and --no-import-tags to skip the tag seed.';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $reset = in_array('--reset', $arguments, true);
        $importTags = !in_array('--no-import-tags', $arguments, true);
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'sqlite') {
            throw new RuntimeException("Unsupported database driver: $driver. SQLite is the supported database.");
        }

        $tableNames = $this->getTableNames();

        if (!$reset && $tableNames !== []) {
            echo "Database is already initialized; no changes made.\n";
            return;
        }

        $initFile = ROOT_DIR . '/private/init/init_sqlite.sql';
        $sql = $this->fileSystemAccessService->readFile($initFile);
        $tagsFile = ROOT_DIR . '/private/init/import_tags.sql';
        $tagsSql = $importTags ? $this->fileSystemAccessService->readFile($tagsFile) : null;

        if ($reset && !$noconfirm) {
            echo "This will drop all tables and reinitialize the database. Proceed? [y/N] ";
            $input = ($this->confirmationInputReader)();
            if (!is_string($input) || ($input |> trim(...) |> strtolower(...)) !== 'y') {
                echo "Aborted.\n";
                return;
            }
        }

        if ($reset && $tableNames === []) {
            echo "No tables to drop.\n";
        }

        $foreignKeysWereEnabled = $this->disableForeignKeys();
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            if ($reset) {
                $this->dropTables($tableNames);
            }

            $this->pdo->exec($sql);
            if ($tagsSql !== null) {
                $this->pdo->exec($tagsSql);
            }
            $baselineCount = $this->recordPresentMigrations();
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $throwable) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $throwable;
        } finally {
            $this->restoreForeignKeys($foreignKeysWereEnabled);
        }

        echo "Initialized database from: $initFile\n";
        echo $importTags
            ? "Imported tags from: $tagsFile\n"
            : "Skipped imported tags (--no-import-tags).\n";
        if ($baselineCount > 0) {
            echo "Recorded $baselineCount baseline migration(s).\n";
        }
        echo $reset ? "Reset complete.\n" : "Initialization complete.\n";
    }

    /**
     * @return list<string>
     */
    private function getTableNames(): array
    {
        $stmt = $this->pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
        );
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * @param list<string> $tableNames
     */
    private function dropTables(array $tableNames): void
    {
        foreach ($tableNames as $tableName) {
            $this->pdo->exec('DROP TABLE IF EXISTS ' . SqlHelper::quoteIdentifier($tableName));
            echo "Dropped table: $tableName\n";
        }
    }

    /**
     * Records every migration file currently shipped in MIGRATION_DIR. The flat
     * schema is kept current by convention, so a fresh install has no migration
     * history left to replay. A database initialized earlier keeps its ledger;
     * only genuinely new files run on the next --migrations.
     */
    private function recordPresentMigrations(): int
    {
        $insert = $this->pdo->prepare(
            'INSERT OR IGNORE INTO migration (filename, checksum) VALUES (:filename, :checksum)'
        );
        $recorded = 0;

        $filenames = [];
        foreach ($this->fileSystemAccessService->listFiles(MIGRATION_DIR) as $file) {
            if (str_ends_with($file, '.sql')) {
                $filenames[] = $file;
            }
        }
        sort($filenames);

        foreach ($filenames as $filename) {
            $path = MIGRATION_DIR . '/' . $filename;
            $insert->execute([
                'filename' => $filename,
                'checksum' => hash('sha256', $this->fileSystemAccessService->readFile($path)),
            ]);
            $recorded += $insert->rowCount();
        }
        return $recorded;
    }

    private function disableForeignKeys(): bool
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
}

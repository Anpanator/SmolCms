<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PDO;
use RuntimeException;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Core\CliCommand\InitializeDatabaseExecutor;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class InitializeDatabaseExecutorTest extends FunctionalTestCase
{
    #[Autowire]
    private InitializeDatabaseExecutor $initializeDatabaseExecutor;

    #[Autowire]
    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
        $this->restoreSchema();
    }

    private function restoreSchema(): void
    {
        $sql = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        if (!is_string($sql)) {
            throw new RuntimeException('Could not read SQLite test schema.');
        }
        $sql = str_replace('CREATE TABLE ', 'CREATE TABLE IF NOT EXISTS ', $sql);
        $this->pdo->exec($sql);
    }

    private function dropTables(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            $tableNames = $this->pdo->query(
                "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tableNames as $tableName) {
                $quoted = '"' . str_replace('"', '""', $tableName) . '"';
                $this->pdo->exec("DROP TABLE IF EXISTS $quoted");
            }
        } finally {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    public function testHandles_returnsInitDb(): void
    {
        self::assertSame(CliCommandFlag::INIT_DB, $this->initializeDatabaseExecutor->handles());
    }

    public function testHelptextDocumentsDefaultImportAndOptOut(): void
    {
        $helptext = $this->initializeDatabaseExecutor->helptext();
        self::assertStringContainsString('private/init/import_tags.sql', $helptext);
        self::assertStringContainsString('--no-import-tags', $helptext);
    }

    public function testExecute_existingDatabaseDoesNotResetByDefault(): void
    {
        $this->pdo->exec("INSERT INTO migration (filename) VALUES ('preserved.sql')");

        ob_start();
        $this->initializeDatabaseExecutor->execute([]);
        $output = ob_get_clean();

        self::assertSame("Database is already initialized; no changes made.\n", $output);
        self::assertSame(
            'preserved.sql',
            $this->pdo->query('SELECT filename FROM migration')->fetchColumn(),
        );
    }

    public function testExecute_emptyDatabaseInitializesWithoutResetOrConfirmation(): void
    {
        $this->dropTables();

        ob_start();
        $this->initializeDatabaseExecutor->execute([]);
        $output = ob_get_clean();

        self::assertSame(
            $this->expectedInitializationHeader()
            . $this->expectedMigrationRecordingLine()
            . "Initialization complete.\n",
            $output,
        );
        $tables = $this->pdo->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertNotEmpty($tables);
        self::assertSame(6087, (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());
    }

    public function testExecute_noImportTagsInitializesSchemaAndBaseSeedOnly(): void
    {
        $this->dropTables();

        ob_start();
        $this->initializeDatabaseExecutor->execute(['--no-import-tags']);
        $output = ob_get_clean();

        self::assertSame(
            $this->expectedInitializationHeader(false)
            . $this->expectedMigrationRecordingLine()
            . "Initialization complete.\n",
            $output,
        );
        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());
        self::assertSame(
            'tagme',
            $this->pdo->query('SELECT name FROM tag')->fetchColumn(),
        );
    }

    public function testExecute_recordsPresentMigrationFilesWithChecksums(): void
    {
        $this->dropTables();

        ob_start();
        $this->initializeDatabaseExecutor->execute(['--no-import-tags']);
        ob_end_clean();

        $rows = $this->pdo->query('SELECT filename, checksum FROM migration ORDER BY filename')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        $files = glob(MIGRATION_DIR . '/*.sql');
        self::assertIsArray($files);
        $expected = [];
        foreach ($files as $path) {
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            $expected[basename($path)] = hash('sha256', $contents);
        }
        ksort($expected);
        self::assertSame($expected, $rows);
    }

    public function testExecute_resetArgumentDropsTablesAndReinitializes(): void
    {
        $this->pdo->exec("INSERT INTO migration (filename) VALUES ('removed.sql')");

        ob_start();
        $this->initializeDatabaseExecutor->execute(['--reset'], true);
        $output = ob_get_clean();

        self::assertStringContainsString("Dropped table: migration\n", $output);
        self::assertStringContainsString("Reset complete.\n", $output);
        self::assertGreaterThan(
            0,
            $this->pdo->query(
                "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"
            )->fetchColumn(),
        );
        self::assertSame(
            [],
            $this->pdo->query("SELECT filename FROM migration WHERE filename = 'removed.sql'")
                ->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    public function testExecute_resetOfEmptyDatabase_reportsNoTablesAndInitializes(): void
    {
        $this->dropTables();

        ob_start();
        $this->initializeDatabaseExecutor->execute(['--reset'], true);
        $output = ob_get_clean();

        self::assertSame(
            "No tables to drop.\n"
            . $this->expectedInitializationHeader()
            . $this->expectedMigrationRecordingLine()
            . "Reset complete.\n",
            $output,
        );
    }

    public function testExecute_resetImportsTagsByDefault(): void
    {
        ob_start();
        $this->initializeDatabaseExecutor->execute(['--reset'], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString("Imported tags from: " . ROOT_DIR . "/private/init/import_tags.sql\n", $output);
        self::assertSame(6087, (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());
    }

    public function testExecute_resetCanSkipImportedTags(): void
    {
        ob_start();
        $this->initializeDatabaseExecutor->execute(['--reset', '--no-import-tags'], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString("Skipped imported tags (--no-import-tags).\n", $output);
        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());
        self::assertSame(
            'tagme',
            $this->pdo->query('SELECT name FROM tag')->fetchColumn(),
        );
    }

    public function testExecute_resetConfirmationAcceptsYesAndDropsTables(): void
    {
        $this->pdo->exec("INSERT INTO migration (filename) VALUES ('confirmed-reset.sql')");
        $this->initializeDatabaseExecutor->setConfirmationInputReader(static fn(): string => "y\n");

        ob_start();
        $this->initializeDatabaseExecutor->execute(['--reset']);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString('Proceed? [y/N]', $output);
        self::assertStringContainsString("Dropped table: migration\n", $output);
        self::assertStringContainsString("Reset complete.\n", $output);
        self::assertSame(
            [],
            $this->pdo->query("SELECT filename FROM migration WHERE filename = 'confirmed-reset.sql'")
                ->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    public function testExecute_resetConfirmationAbortsWithoutDroppingTables(): void
    {
        $this->pdo->exec("INSERT INTO migration (filename) VALUES ('preserved-after-abort.sql')");
        $this->initializeDatabaseExecutor->setConfirmationInputReader(static fn(): string => "n\n");

        ob_start();
        $this->initializeDatabaseExecutor->execute(['--reset']);
        $output = ob_get_clean();

        self::assertSame(
            "This will drop all tables and reinitialize the database. Proceed? [y/N] Aborted.\n",
            $output,
        );
        self::assertSame(
            'preserved-after-abort.sql',
            $this->pdo->query('SELECT filename FROM migration')->fetchColumn(),
        );
        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM migration')->fetchColumn());
    }

    public function testExecute_resetConfirmationFalseInputAbortsWithoutDroppingTables(): void
    {
        $this->pdo->exec("INSERT INTO migration (filename) VALUES ('preserved-after-eof.sql')");
        $this->initializeDatabaseExecutor->setConfirmationInputReader(static fn(): false => false);

        ob_start();
        $this->initializeDatabaseExecutor->execute(['--reset']);
        $output = ob_get_clean();

        self::assertSame(
            "This will drop all tables and reinitialize the database. Proceed? [y/N] Aborted.\n",
            $output,
        );
        self::assertSame(
            'preserved-after-eof.sql',
            $this->pdo->query('SELECT filename FROM migration')->fetchColumn(),
        );
    }

    public function testExecute_resetQuotesAwkwardTableIdentifiers(): void
    {
        $this->pdo->exec('CREATE TABLE "select" (id INTEGER PRIMARY KEY)');
        $this->pdo->exec('CREATE TABLE "odd""name" (id INTEGER PRIMARY KEY)');

        ob_start();
        $this->initializeDatabaseExecutor->execute(['--reset'], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString('Dropped table: select', $output);

        $tables = $this->pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ('select', 'odd\"name')"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([], $tables);
    }

    private function expectedInitializationHeader(bool $importTags = true): string
    {
        return 'Initialized database from: ' . ROOT_DIR . "/private/init/init_sqlite.sql\n"
            . ($importTags
                ? 'Imported tags from: ' . ROOT_DIR . "/private/init/import_tags.sql\n"
                : "Skipped imported tags (--no-import-tags).\n");
    }

    private function expectedMigrationRecordingLine(): string
    {
        $files = glob(MIGRATION_DIR . '/*.sql');
        self::assertIsArray($files);
        $count = count($files);
        return $count > 0 ? "Recorded $count baseline migration(s).\n" : '';
    }
}

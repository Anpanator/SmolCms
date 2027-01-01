<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use PDO;
use SmolCms\Service\Core\CliCommand\InitializeDatabaseExecutor;
use SmolCms\Service\Core\CliCommand\MigrationsExecutor;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class DatabaseInitializationTest extends FunctionalTestCase
{
    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private InitializeDatabaseExecutor $initializeDatabaseExecutor;

    #[Autowire]
    private MigrationsExecutor $migrationsExecutor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropAllTables();
    }

    private function dropAllTables(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            $tables = $this->pdo->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                $quoted = '"' . str_replace('"', '""', $table) . '"';
                $this->pdo->exec("DROP TABLE IF EXISTS $quoted");
            }
        } finally {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    public function testFreshInitInitializesConsolidatedSchemaAndMigrationsHaveNothingToRun(): void
    {
        ob_start();
        $this->initializeDatabaseExecutor->execute([], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString(
            'Initialized database from: ' . ROOT_DIR . "/private/init/init_sqlite.sql\n",
            $output,
        );
        self::assertStringContainsString(
            'Imported tags from: ' . ROOT_DIR . "/private/init/import_tags.sql\n",
            $output,
        );
        self::assertStringContainsString("Initialization complete.\n", $output);
        self::assertSame(6087, (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());

        $presentFiles = glob(MIGRATION_DIR . '/*.sql');
        self::assertIsArray($presentFiles);
        sort($presentFiles);
        $expectedLedger = $presentFiles
            |> array_map(basename(...), ?)
            |> array_values(...);
        $recorded = $this->pdo->query(
            'SELECT filename FROM migration ORDER BY filename'
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame($expectedLedger, $recorded);

        ob_start();
        $this->migrationsExecutor->execute([], true);
        $migrationsOutput = ob_get_clean();

        if ($presentFiles === []) {
            self::assertSame("No migration files found.\n", $migrationsOutput);
        } else {
            self::assertIsString($migrationsOutput);
            self::assertStringContainsString('All migrations have already been executed.', $migrationsOutput);
        }
    }

    public function testNoImportTagsInitializesSchemaAndBaseSeedOnly(): void
    {
        ob_start();
        $this->initializeDatabaseExecutor->execute(['--no-import-tags'], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString("Skipped imported tags (--no-import-tags).\n", $output);
        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());
        self::assertSame('tagme', $this->pdo->query('SELECT name FROM tag')->fetchColumn());
        self::assertSame(3, (int)$this->pdo->query('SELECT COUNT(*) FROM tag_category')->fetchColumn());
    }
}

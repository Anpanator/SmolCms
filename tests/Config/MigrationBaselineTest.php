<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use PDO;
use RuntimeException;
use SmolCms\Service\Core\CliCommand\BaselineMigrationsExecutor;
use SmolCms\Service\Core\CliCommand\InitializeDatabaseExecutor;
use SmolCms\Service\Core\CliCommand\MigrationsExecutor;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class MigrationBaselineTest extends FunctionalTestCase
{
    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private InitializeDatabaseExecutor $initializeDatabaseExecutor;

    #[Autowire]
    private MigrationsExecutor $migrationsExecutor;

    #[Autowire]
    private BaselineMigrationsExecutor $baselineMigrationsExecutor;

    #[Autowire]
    private FileSystemAccessService $fileSystemAccessService;

    /** @var list<string> */
    private array $temporaryFiles = [];
    private ?string $temporaryDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropAllTables();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        if ($this->temporaryDirectory !== null && is_dir($this->temporaryDirectory)) {
            rmdir($this->temporaryDirectory);
        }
        parent::tearDown();
    }

    private function dropAllTables(): void
    {
        $tables = $this->pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $quoted = '"' . str_replace('"', '""', $table) . '"';
            $this->pdo->exec("DROP TABLE IF EXISTS $quoted");
        }
    }

    /**
     * @return list<string>
     */
    private function migrationFiles(): array
    {
        $files = glob(MIGRATION_DIR . '/*.sql');
        self::assertIsArray($files);
        sort($files);
        return $files;
    }

    /**
     * @return list<string>
     */
    private function legacyBaselineFiles(): array
    {
        $lines = file(MIGRATION_BASELINE_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        return $lines
            |> array_map(trim(...), ?)
            |> array_filter(?, static fn(string $line): bool => $line !== '' && !str_starts_with($line, '#'))
            |> array_values(...);
    }

    private function initializeDatabase(): int
    {
        ob_start();
        $this->initializeDatabaseExecutor->execute([], true);
        ob_end_clean();

        return count($this->migrationFiles());
    }

    private function simulateLegacyLedger(): void
    {
        $legacyFiles = array_slice($this->legacyBaselineFiles(), 0, 5);
        $placeholders = count($legacyFiles)
            |> array_fill(0, ?, '?')
            |> implode(', ', ?);
        $statement = $this->pdo->prepare("DELETE FROM migration WHERE filename NOT IN ($placeholders)");
        $statement->execute($legacyFiles);
    }

    public function testFreshInitRecordsEveryShippedMigrationAndMigrationsAreANoOp(): void
    {
        $shippedCount = $this->initializeDatabase();

        $rows = $this->pdo->query('SELECT filename, checksum FROM migration ORDER BY filename')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertCount($shippedCount, $rows);
        foreach ($this->migrationFiles() as $file) {
            $filename = basename($file);
            self::assertArrayHasKey($filename, $rows);
            self::assertSame(hash('sha256', (string)file_get_contents($file)), $rows[$filename]);
        }

        ob_start();
        $this->migrationsExecutor->execute([], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString('All migrations have already been executed.', $output);
    }

    public function testLegacyLedgerRepairBackfillsBaselineWithoutReplayingMigrationSeven(): void
    {
        $this->initializeDatabase();
        $this->pdo->exec(
            "INSERT INTO user (login_name, password, display_name, state, register_date, access_level) "
            . "VALUES ('legacy-migration-user', 'hash', 'Legacy Migration User', 'active', '2026-01-01 00:00:00', 10)"
        );
        $userId = (int)$this->pdo->lastInsertId();
        $deletedAt = '2026-11-01 12:34:56';
        $this->pdo->exec(
            "INSERT INTO image (user_id, upload_date, status, checksum, original_extension, deleted_at) "
            . "VALUES ($userId, '2026-10-01 00:00:00', 'accepted', '" . str_repeat('a', 64) . "', 'png', '$deletedAt')"
        );
        $this->simulateLegacyLedger();

        ob_start();
        $this->migrationsExecutor->execute([], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString(
            'Skipped migration (effects already present): 2026-10-28_00-00-00__add_image_deleted_at.sql',
            $output,
        );
        self::assertStringNotContainsString(
            'Executed migration: 2026-10-28_00-00-00__add_image_deleted_at.sql',
            $output,
        );
        // Genuinely new migrations (not in the legacy manifest) still run.
        self::assertStringContainsString(
            'Executed migration: 2026-11-14_00-00-00__add_session_created_index.sql',
            $output,
        );
        self::assertSame(
            $deletedAt,
            $this->pdo->query('SELECT deleted_at FROM image')->fetchColumn(),
        );

        $recorded = (int)$this->pdo->query('SELECT COUNT(*) FROM migration')->fetchColumn();
        self::assertSame(count($this->migrationFiles()), $recorded);

        ob_start();
        $this->migrationsExecutor->execute([], true);
        $secondOutput = ob_get_clean();
        self::assertIsString($secondOutput);
        self::assertStringContainsString('All migrations have already been executed.', $secondOutput);
    }

    public function testNewMigrationAfterBaselineIsApplied(): void
    {
        $this->initializeDatabase();

        $this->temporaryDirectory = MIGRATION_DIR . '/baseline-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->temporaryDirectory, 0777, true));
        $filename = '9999-01-01_00-00-00__baseline_test.sql';
        $path = $this->temporaryDirectory . '/' . $filename;
        $this->temporaryFiles[] = $path;
        file_put_contents($path, 'CREATE TABLE baseline_new_migration (id INTEGER PRIMARY KEY);');

        $executor = new MigrationsExecutor(
            $this->temporaryDirectory,
            $this->pdo,
            $this->fileSystemAccessService,
            MIGRATION_BASELINE_FILE,
        );
        ob_start();
        $executor->execute([], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString("Executed migration: $filename", $output);
        self::assertSame(
            ['baseline_new_migration'],
            $this->pdo->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'baseline_new_migration'"
            )->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    public function testChangedAppliedMigrationFailsTheCommand(): void
    {
        $this->initializeDatabase();
        $filename = basename($this->migrationFiles()[0]);
        $this->pdo->prepare('UPDATE migration SET checksum = :checksum WHERE filename = :filename')
            ->execute(['checksum' => str_repeat('0', 64), 'filename' => $filename]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Applied migration changed: $filename");
        $this->migrationsExecutor->execute([], true);
    }

    public function testProductionConnectionMigrationsPreserveChildRowsAndForeignKeys(): void
    {
        $databasePath = sys_get_temp_dir() . '/smolcms-migration-' . bin2hex(random_bytes(8)) . '.sq3';
        try {
            $pdo = new DatabaseConnection('sqlite:' . $databasePath);
            ob_start();
            (new InitializeDatabaseExecutor($pdo, $this->fileSystemAccessService))->execute([], true);
            ob_end_clean();

            $this->pdo = $pdo;
            $this->simulateLegacyLedger();
            $pdo->exec(
                "INSERT INTO user (login_name, password, display_name, state, register_date, access_level) "
                . "VALUES ('migration-user', 'hash', 'Migration User', 'active', '2026-01-01 00:00:00', 10)"
            );
            $userId = (int)$pdo->lastInsertId();
            $pdo->exec(
                "INSERT INTO image (user_id, upload_date, status, checksum, original_extension) "
                . "VALUES ($userId, '2026-01-02 00:00:00', 'accepted', '" . str_repeat('b', 64) . "', 'png')"
            );
            $imageId = (int)$pdo->lastInsertId();
            $pdo->exec(
                "INSERT INTO tag (name, category_id) SELECT 'migration-tag', id FROM tag_category WHERE name = 'General'"
            );
            $tagId = (int)$pdo->lastInsertId();
            $pdo->exec("INSERT INTO image_tag (image_id, tag_id) VALUES ($imageId, $tagId)");

            ob_start();
            (new MigrationsExecutor(
                MIGRATION_DIR,
                $pdo,
                $this->fileSystemAccessService,
                MIGRATION_BASELINE_FILE,
            ))->execute([], true);
            ob_end_clean();

            self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM image_tag')->fetchColumn());
            $image = $pdo->query('SELECT id, user_id FROM image')->fetch(\PDO::FETCH_ASSOC);
            self::assertIsArray($image);
            self::assertSame($imageId, (int)$image['id']);
            self::assertSame($userId, (int)$image['user_id']);
            $tag = $pdo->query(
                "SELECT id, name FROM tag WHERE name = 'migration-tag'"
            )->fetch(\PDO::FETCH_ASSOC);
            self::assertIsArray($tag);
            self::assertSame($tagId, (int)$tag['id']);
            self::assertSame('migration-tag', $tag['name']);
            $indexes = $pdo->query(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%'"
            )->fetchAll(\PDO::FETCH_COLUMN);
            self::assertContains('idx_image_sample_filename', $indexes);
            self::assertContains('idx_image_download_filename', $indexes);
            self::assertContains('idx_tag_category', $indexes);
            foreach (['image', 'tag', 'image_tag'] as $table) {
                $foreignKeys = $pdo->query('PRAGMA foreign_key_list("' . $table . '")')->fetchAll(\PDO::FETCH_ASSOC);
                self::assertNotEmpty($foreignKeys, "Missing foreign keys on $table");
            }
            self::assertSame(
                count($this->migrationFiles()),
                (int)$pdo->query('SELECT COUNT(*) FROM migration')->fetchColumn(),
            );
        } finally {
            unset($pdo, $this->pdo);
            foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    public function testExplicitBaselineRepairOnlyRecordsTheLegacyManifest(): void
    {
        $this->initializeDatabase();
        $this->simulateLegacyLedger();

        ob_start();
        $this->baselineMigrationsExecutor->execute([], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString('Recorded 3 baseline migration(s).', $output);
        self::assertSame(
            count($this->legacyBaselineFiles()),
            (int)$this->pdo->query('SELECT COUNT(*) FROM migration')->fetchColumn(),
        );

        // The new migrations were deliberately not baselined and still apply.
        ob_start();
        $this->migrationsExecutor->execute([], true);
        $migrationsOutput = ob_get_clean();
        self::assertIsString($migrationsOutput);
        self::assertStringContainsString(
            'Executed migration: 2026-11-14_00-00-00__add_session_created_index.sql',
            $migrationsOutput,
        );
    }
}

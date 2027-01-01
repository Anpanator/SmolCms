<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PDO;
use RuntimeException;
use SmolCms\Service\Core\CliCommand\SqliteSchemaHelper;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\FileSystemTestUtils;
use SmolCms\TestUtils\SimpleTestCase;

class SqliteSchemaHelperTest extends SimpleTestCase
{
    private string $migrationDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrationDir = ROOT_DIR . '/private/sql/test-sqlite-schema-helper-' . bin2hex(random_bytes(8));
        if (!mkdir($this->migrationDir, 0777, true)) {
            throw new RuntimeException('Could not create temporary migration directory.');
        }
    }

    protected function tearDown(): void
    {
        FileSystemTestUtils::removeDirectoryRecursive($this->migrationDir);
        parent::tearDown();
    }

    public function testDisableAndRestoreForeignKeysRoundTrip(): void
    {
        $pdo = $this->createPdo();
        $pdo->exec('PRAGMA foreign_keys = ON');

        $wasEnabled = SqliteSchemaHelper::disableForeignKeys($pdo);

        self::assertTrue($wasEnabled);
        self::assertSame(0, (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn());
        SqliteSchemaHelper::restoreForeignKeys($pdo, $wasEnabled);
        self::assertSame(1, (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn());
    }

    public function testDisableForeignKeysReportsDisabledState(): void
    {
        $pdo = $this->createPdo();

        $wasEnabled = SqliteSchemaHelper::disableForeignKeys($pdo);

        self::assertFalse($wasEnabled);
        SqliteSchemaHelper::restoreForeignKeys($pdo, $wasEnabled);
        self::assertSame(0, (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn());
    }

    public function testOpenTransactionPreventsPragmaChange(): void
    {
        $pdo = $this->createPdo();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->beginTransaction();

        $wasEnabled = SqliteSchemaHelper::disableForeignKeys($pdo);

        self::assertTrue($wasEnabled);
        self::assertSame(1, (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn());
        $pdo->rollBack();
    }

    public function testMigrationFilesAreFilteredSortedAndChecksummed(): void
    {
        file_put_contents($this->migrationDir . '/002_b.sql', "SELECT 2;\n");
        file_put_contents($this->migrationDir . '/001_a.sql', "SELECT 1;\n");
        file_put_contents($this->migrationDir . '/notes.txt', 'ignored');
        $fileSystemAccessService = new FileSystemAccessService(ROOT_DIR . '/private/sql');

        $filenames = SqliteSchemaHelper::migrationFilenames($fileSystemAccessService, $this->migrationDir);
        self::assertSame(['001_a.sql', '002_b.sql'], $filenames);

        $contents = SqliteSchemaHelper::readMigrationFiles(
            $fileSystemAccessService,
            $this->migrationDir,
            $filenames,
        );
        self::assertSame(
            ['001_a.sql' => "SELECT 1;\n", '002_b.sql' => "SELECT 2;\n"],
            $contents,
        );
        self::assertSame(
            [
                '001_a.sql' => hash('sha256', "SELECT 1;\n"),
                '002_b.sql' => hash('sha256', "SELECT 2;\n"),
            ],
            SqliteSchemaHelper::checksumsByFilename($contents),
        );
    }

    private function createPdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }
}

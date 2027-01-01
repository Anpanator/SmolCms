<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PDO;
use RuntimeException;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Core\CliCommand\MigrationsExecutor;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class MigrationsExecutorTest extends FunctionalTestCase
{
    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private FileSystemAccessService $fileSystemAccessService;

    private MigrationsExecutor $testee;
    private string $migrationDir;
    private string $testToken;
    /** @var list<string> */
    private array $migrationFiles = [];
    /** @var list<string> */
    private array $migrationRows = [];
    /** @var list<string> */
    private array $migrationTables = [];
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->testToken = bin2hex(random_bytes(8));
        $this->migrationDir = ROOT_DIR . '/private/sql/cli-migrations-' . $this->testToken;
        if (!mkdir($this->migrationDir, 0777, true)) {
            throw new RuntimeException("Could not create test migration directory: {$this->migrationDir}");
        }
        $this->testee = new MigrationsExecutor(
            $this->migrationDir,
            $this->pdo,
            $this->fileSystemAccessService
        );
    }

    protected function tearDown(): void
    {
        $statement = $this->pdo->prepare('DELETE FROM migration WHERE filename = :filename');
        foreach ($this->migrationRows as $filename) {
            $statement->execute(['filename' => $filename]);
        }

        foreach ($this->migrationTables as $tableName) {
            $this->pdo->exec("DROP TABLE IF EXISTS $tableName");
        }

        foreach ($this->migrationFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir($this->migrationDir)) {
            rmdir($this->migrationDir);
        }

        parent::tearDown();
    }

    private function createMigration(string $filename, string $sql): void
    {
        $path = $this->migrationDir . '/' . $filename;
        $this->migrationFiles[] = $path;
        $this->migrationRows[] = $filename;
        file_put_contents($path, $sql);
    }

    private function addTableMigration(string $filename, string $tableName): void
    {
        $this->migrationTables[] = $tableName;
        $this->createMigration($filename, "CREATE TABLE $tableName (id INTEGER PRIMARY KEY);");
    }

    private function prepareGlobalUniquenessMigration(): string
    {
        $filename = '2026-12-18_04-00-00__enforce_global_project_identifier_uniqueness.sql';
        $sql = file_get_contents(ROOT_DIR . '/private/sql/' . $filename);
        self::assertIsString($sql);
        $this->createMigration($filename, $sql);
        $this->pdo->exec('DROP INDEX idx_project_task_short');
        $this->pdo->exec('DROP INDEX idx_project_task_project_id_value');
        $this->insertMigrationUser();

        return $filename;
    }

    private function insertMigrationUser(): void
    {
        $this->pdo->exec(
            "INSERT INTO user (id, login_name, password, display_name, state, register_date, access_level) "
            . "VALUES (1, 'migration-owner', 'hash', 'Migration Owner', 'active', "
            . "'2026-12-12 01:00:00', 10)"
        );
    }

    private function insertMigrationProject(int $id, string $taskShort): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO project (id, name, slug, task_short, owner_id, next_task_number, created) '
            . 'VALUES (:id, :name, :slug, :task_short, 1, 1, :created)'
        );
        $statement->execute([
            'id' => $id,
            'name' => 'Migration Project ' . $id,
            'slug' => 'migration-project-' . $id,
            'task_short' => $taskShort,
            'created' => '2026-12-12 01:00:00',
        ]);
    }

    private function insertMigrationMembership(
        int $id,
        int $projectId,
        string $projectIdValue,
        int $sequence = 1,
    ): void {
        $this->pdo->exec(
            "INSERT INTO project_state (id, project_id, name, kind, position) "
            . "VALUES ($id, $projectId, 'State $id', 'custom', 1); "
            . "INSERT INTO task (id, title, description, priority, created, updated) "
            . "VALUES ($id, 'Task $id', '', 5, '2026-12-12 01:00:00', '2026-12-12 01:00:00');"
        );
        $statement = $this->pdo->prepare(
            'INSERT INTO project_task '
            . '(id, project_id, task_id, state_id, project_id_value, sequence, added, state_changed_at) '
            . 'VALUES (:id, :project_id, :task_id, :state_id, :project_id_value, :sequence, :added, :added)'
        );
        $statement->execute([
            'id' => $id,
            'project_id' => $projectId,
            'task_id' => $id,
            'state_id' => $id,
            'project_id_value' => $projectIdValue,
            'sequence' => $sequence,
            'added' => '2026-12-12 01:00:00',
        ]);
    }

    private function runMigrationCapturingOutput(): string
    {
        ob_start();
        try {
            $this->testee->execute([], true);
        } finally {
            $output = ob_get_clean();
        }
        self::assertIsString($output);
        return $output;
    }

    private function runMigrationCapturingFailure(): RuntimeException
    {
        $failure = null;
        ob_start();
        try {
            $this->testee->execute([], true);
        } catch (RuntimeException $exception) {
            $failure = $exception;
        } finally {
            ob_end_clean();
        }
        if ($failure === null) {
            self::fail('Expected the global uniqueness migration to abort.');
        }
        return $failure;
    }

    public function testHandles_returnsMigrations(): void
    {
        $this->assertSame(CliCommandFlag::MIGRATIONS, $this->testee->handles());
    }

    public function testExecute_runsPendingMigrationAndRecordsIt(): void
    {
        $filename = '001_' . $this->testToken . '_single.sql';
        $tableName = 'migration_test_' . $this->testToken . '_single';
        $this->addTableMigration($filename, $tableName);

        ob_start();
        $this->testee->execute([], true);
        ob_end_clean();

        $stmt = $this->pdo->prepare('SELECT filename FROM migration WHERE filename = :filename');
        $stmt->execute(['filename' => $filename]);
        $executed = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([$filename], $executed);

        $tables = $this->pdo->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name='$tableName'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([$tableName], $tables);
    }

    public function testExecute_confirmationAbortLeavesMigrationUnapplied(): void
    {
        $filename = '001_' . $this->testToken . '_confirm_abort.sql';
        $tableName = 'migration_test_' . $this->testToken . '_confirm_abort';
        $this->addTableMigration($filename, $tableName);
        $this->testee->setConfirmationInputReader(static fn(): string => "n\n");

        ob_start();
        $this->testee->execute([], false);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString(
            "The following migrations will be executed:\n  $filename\nProceed? [y/N] Aborted.\n",
            $output,
        );
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM migration WHERE filename = :filename');
        $statement->execute(['filename' => $filename]);
        self::assertSame(0, (int)$statement->fetchColumn());
        $tables = $this->pdo->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name='$tableName'"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([], $tables);
    }

    public function testExecute_confirmationSeamAcceptsTrimmedUppercaseYes(): void
    {
        $filename = '001_' . $this->testToken . '_confirm_accept.sql';
        $tableName = 'migration_test_' . $this->testToken . '_confirm_accept';
        $this->addTableMigration($filename, $tableName);
        $this->testee->setConfirmationInputReader(static fn(): string => "  Y \n");

        ob_start();
        $this->testee->execute([], false);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString("Executed migration: $filename\n", $output);
        self::assertStringContainsString("Migrations complete.\n", $output);
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM migration WHERE filename = :filename');
        $statement->execute(['filename' => $filename]);
        self::assertSame(1, (int)$statement->fetchColumn());
    }

    public function testExecute_confirmationSeamTreatsFalseInputAsAbort(): void
    {
        $filename = '001_' . $this->testToken . '_confirm_eof.sql';
        $tableName = 'migration_test_' . $this->testToken . '_confirm_eof';
        $this->addTableMigration($filename, $tableName);
        $this->testee->setConfirmationInputReader(static fn(): false => false);

        ob_start();
        $this->testee->execute([], false);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringEndsWith("Proceed? [y/N] Aborted.\n", $output);
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM migration WHERE filename = :filename');
        $statement->execute(['filename' => $filename]);
        self::assertSame(0, (int)$statement->fetchColumn());
    }

    public function testExecute_doesNotRerunAlreadyExecutedMigration(): void
    {
        $filename = '001_' . $this->testToken . '_duplicate.sql';
        $tableName = 'migration_test_' . $this->testToken . '_duplicate';
        $this->addTableMigration($filename, $tableName);

        ob_start();
        $this->testee->execute([], true);
        ob_end_clean();

        ob_start();
        $this->testee->execute([], true);
        $output = ob_get_clean();

        $this->assertStringContainsString('All migrations have already been executed.', $output);

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM migration WHERE filename = :filename');
        $stmt->execute(['filename' => $filename]);
        $count = (int)$stmt->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testExecute_noMigrationFiles_outputsMessage(): void
    {
        $this->expectOutputString("No migration files found.\n");
        $this->testee->execute([], true);
    }

    public function testExecute_skipsEmptyMigrationFile(): void
    {
        $filename = '001_' . $this->testToken . '_empty.sql';
        $this->createMigration($filename, '');

        ob_start();
        $this->testee->execute([], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        $this->assertStringContainsString("Skipping empty migration: $filename", $output);
    }

    public function testExecute_runsMultiplePendingMigrationsInFilenameOrder(): void
    {
        $laterFilename = '002_' . $this->testToken . '_later.sql';
        $earlierFilename = '001_' . $this->testToken . '_earlier.sql';
        $laterTable = 'migration_test_' . $this->testToken . '_later';
        $earlierTable = 'migration_test_' . $this->testToken . '_earlier';
        $this->addTableMigration($laterFilename, $laterTable);
        $this->addTableMigration($earlierFilename, $earlierTable);

        ob_start();
        $this->testee->execute([], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        $earlierPosition = strpos($output, "Executed migration: $earlierFilename");
        $laterPosition = strpos($output, "Executed migration: $laterFilename");
        self::assertIsInt($earlierPosition);
        self::assertIsInt($laterPosition);
        self::assertLessThan($laterPosition, $earlierPosition);

        $stmt = $this->pdo->query(
            "SELECT filename FROM migration WHERE filename IN ('$earlierFilename', '$laterFilename') ORDER BY rowid"
        );
        self::assertSame([$earlierFilename, $laterFilename], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testExecute_failedMigrationThrowsAndIsNotRecorded(): void
    {
        $filename = '001_' . $this->testToken . '_failed.sql';
        $this->createMigration($filename, 'THIS IS NOT VALID SQL;');

        try {
            $this->testee->execute([], true);
            self::fail('A failed migration must abort the command with an exception.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString("Failed to execute migration $filename:", $exception->getMessage());
        }

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM migration WHERE filename = :filename');
        $stmt->execute(['filename' => $filename]);
        self::assertSame(0, (int)$stmt->fetchColumn());
    }

    public function testExecute_failedMigrationRollsBackItsTransaction(): void
    {
        $tableName = 'migration_test_' . $this->testToken . '_rollback';
        $filename = '001_' . $this->testToken . '_rollback.sql';
        $this->createMigration(
            $filename,
            "CREATE TABLE $tableName (id INTEGER PRIMARY KEY);\nTHIS IS NOT VALID SQL;"
        );

        try {
            $this->testee->execute([], true);
            self::fail('A failed migration must abort the command with an exception.');
        } catch (RuntimeException) {
            // expected
        }

        $tables = $this->pdo->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name='$tableName'"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([], $tables);
    }

    public function testExecute_migrationWithOwnTransactionIsNotWrappedAgain(): void
    {
        $filename = '001_' . $this->testToken . '_own_transaction.sql';
        $tableName = 'migration_test_' . $this->testToken . '_own_transaction';
        $this->migrationTables[] = $tableName;
        $this->createMigration(
            $filename,
            "BEGIN TRANSACTION;\nCREATE TABLE $tableName (id INTEGER PRIMARY KEY);\nCOMMIT;\n"
        );

        ob_start();
        $this->testee->execute([], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString("Executed migration: $filename", $output);
        $tables = $this->pdo->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name='$tableName'"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([$tableName], $tables);
    }

    public function testExecute_changedAppliedMigrationFailsTheCommand(): void
    {
        $filename = '001_' . $this->testToken . '_checksum.sql';
        $tableName = 'migration_test_' . $this->testToken . '_checksum';
        $this->addTableMigration($filename, $tableName);

        ob_start();
        $this->testee->execute([], true);
        ob_end_clean();

        file_put_contents($this->migrationDir . '/' . $filename, "CREATE TABLE {$tableName}_changed (id INTEGER);");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Applied migration changed: $filename");
        $this->testee->execute([], true);
    }

    public function testExecute_backfillsChecksumForLegacyLedgerRow(): void
    {
        $filename = '001_' . $this->testToken . '_legacy.sql';
        $tableName = 'migration_test_' . $this->testToken . '_legacy';
        $this->createMigration($filename, "CREATE TABLE $tableName (id INTEGER PRIMARY KEY);");
        $this->pdo->prepare('INSERT INTO migration (filename) VALUES (:filename)')
            ->execute(['filename' => $filename]);

        ob_start();
        $this->testee->execute([], true);
        ob_end_clean();

        $stmt = $this->pdo->prepare('SELECT checksum FROM migration WHERE filename = :filename');
        $stmt->execute(['filename' => $filename]);
        self::assertSame(
            hash('sha256', (string)file_get_contents($this->migrationDir . '/' . $filename)),
            $stmt->fetchColumn(),
        );
    }

    public function testGlobalUniquenessMigrationCreatesUniqueIndexesAndRecordsChecksum(): void
    {
        $filename = $this->prepareGlobalUniquenessMigration();
        $this->insertMigrationProject(1, 'ABC');
        $this->insertMigrationMembership(1, 1, 'ABC-1');

        $output = $this->runMigrationCapturingOutput();

        self::assertStringContainsString("Executed migration: $filename", $output);
        foreach (['idx_project_task_short', 'idx_project_task_project_id_value'] as $index) {
            $sql = $this->pdo->query(
                "SELECT sql FROM sqlite_master WHERE type = 'index' AND name = '$index'"
            )->fetchColumn();
            self::assertIsString($sql);
            self::assertStringContainsString('CREATE UNIQUE INDEX', $sql);
        }
        $statement = $this->pdo->prepare('SELECT checksum FROM migration WHERE filename = :filename');
        $statement->execute(['filename' => $filename]);
        self::assertSame(
            hash('sha256', (string)file_get_contents($this->migrationDir . '/' . $filename)),
            $statement->fetchColumn(),
        );
    }

    public function testGlobalUniquenessMigrationRejectsChangedAppliedFile(): void
    {
        $filename = $this->prepareGlobalUniquenessMigration();
        $this->insertMigrationProject(1, 'ABC');
        $this->runMigrationCapturingOutput();
        file_put_contents($this->migrationDir . '/' . $filename, '-- changed after apply');

        $failure = $this->runMigrationCapturingFailure();

        self::assertStringContainsString("Applied migration changed: $filename", $failure->getMessage());
    }

    public function testGlobalUniquenessMigrationAbortsOnCaseVariantShortDuplicates(): void
    {
        $filename = $this->prepareGlobalUniquenessMigration();
        $this->insertMigrationProject(1, 'ABC');
        $this->insertMigrationProject(2, 'abc');

        $failure = $this->runMigrationCapturingFailure();

        self::assertStringContainsString('duplicate task_short', $failure->getMessage());
        $this->assertGlobalUniquenessIndexesMissing();
        self::assertSame(2, (int)$this->pdo->query('SELECT COUNT(*) FROM project')->fetchColumn());
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM migration WHERE filename = :filename');
        $statement->execute(['filename' => $filename]);
        $ledgerCount = (int)$statement->fetchColumn();
        $statement->closeCursor();
        unset($statement);
        self::assertSame(0, $ledgerCount);

        // An operator can resolve the duplicate explicitly and retry; the
        // migration never chooses a surviving Short or renames either row.
        $this->pdo->exec('DELETE FROM project WHERE id = 2');
        $this->runMigrationCapturingOutput();
        self::assertSame('ABC', $this->pdo->query('SELECT task_short FROM project WHERE id = 1')->fetchColumn());
    }

    public function testGlobalUniquenessMigrationAbortsOnCaseVariantProjectIdDuplicates(): void
    {
        $this->prepareGlobalUniquenessMigration();
        $this->insertMigrationProject(1, 'AAA');
        $this->insertMigrationProject(2, 'BBB');
        $this->insertMigrationMembership(1, 1, 'AAA-1');
        $this->insertMigrationMembership(2, 2, 'aaa-1');

        $failure = $this->runMigrationCapturingFailure();

        self::assertStringContainsString('duplicate project_id_value', $failure->getMessage());
        $this->assertGlobalUniquenessIndexesMissing();
        self::assertSame(
            ['AAA-1', 'aaa-1'],
            $this->pdo->query('SELECT project_id_value FROM project_task ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    public function testGlobalUniquenessMigrationAbortsOnMismatchedMembership(): void
    {
        $this->prepareGlobalUniquenessMigration();
        $this->insertMigrationProject(1, 'ABC');
        $this->insertMigrationMembership(1, 1, 'XYZ-1');

        $failure = $this->runMigrationCapturingFailure();

        self::assertStringContainsString('does not match its current project Short and sequence', $failure->getMessage());
        $this->assertGlobalUniquenessIndexesMissing();
        self::assertSame('XYZ-1', $this->pdo->query('SELECT project_id_value FROM project_task')->fetchColumn());
    }

    private function assertGlobalUniquenessIndexesMissing(): void
    {
        $indexes = $this->pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'index' "
            . "AND name IN ('idx_project_task_short', 'idx_project_task_project_id_value')"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([], $indexes);
    }

    public function testExecute_missingMigrationDirectory_outputsError(): void
    {
        $missingDirectory = $this->migrationDir . '/missing';
        $executor = new MigrationsExecutor($missingDirectory, $this->pdo, $this->fileSystemAccessService);

        $this->expectOutputString("Migration directory not found: $missingDirectory\n");
        $executor->execute([], true);
    }
}

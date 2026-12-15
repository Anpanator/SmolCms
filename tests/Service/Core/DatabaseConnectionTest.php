<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PDO;
use PDOException;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\TestUtils\SimpleTestCase;

class DatabaseConnectionTest extends SimpleTestCase
{
    private string $databaseFile;
    private DatabaseConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $databaseFile = tempnam(sys_get_temp_dir(), 'smolcms-db-');
        if ($databaseFile === false) {
            self::fail('Could not create a temporary database file.');
        }
        $this->databaseFile = $databaseFile;
        $this->connection = new DatabaseConnection('sqlite:' . $this->databaseFile);
    }

    protected function tearDown(): void
    {
        unset($this->connection);
        foreach ([$this->databaseFile, $this->databaseFile . '-wal', $this->databaseFile . '-shm'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public function testConnectionAppliesReliabilityPragmas(): void
    {
        self::assertSame(
            'wal',
            (string)$this->connection->query('PRAGMA journal_mode')->fetchColumn()
                |> strtolower(...),
        );
        self::assertSame(5000, (int)$this->connection->query('PRAGMA busy_timeout')->fetchColumn());
        self::assertSame(1, (int)$this->connection->query('PRAGMA synchronous')->fetchColumn());
        self::assertSame(1, (int)$this->connection->query('PRAGMA foreign_keys')->fetchColumn());
    }

    public function testConnectionEnforcesForeignKeysAndCascadeDeletes(): void
    {
        $this->connection->exec('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
        $this->connection->exec(
            'CREATE TABLE child (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL, '
            . 'FOREIGN KEY (parent_id) REFERENCES parent (id) ON DELETE CASCADE)'
        );
        $this->connection->exec('INSERT INTO parent (id) VALUES (1)');
        $this->connection->exec('INSERT INTO child (id, parent_id) VALUES (10, 1)');

        $this->connection->exec('DELETE FROM parent WHERE id = 1');
        self::assertSame(0, (int)$this->connection->query('SELECT COUNT(*) FROM child')->fetchColumn());

        $this->expectException(PDOException::class);
        $this->connection->exec('INSERT INTO child (id, parent_id) VALUES (11, 999)');
    }

    public function testMemoryConnectionUsesForeignKeyPragmaToo(): void
    {
        $connection = new DatabaseConnection('sqlite::memory:');
        self::assertSame(1, (int)$connection->query('PRAGMA foreign_keys')->fetchColumn());
        self::assertSame(5000, (int)$connection->query('PRAGMA busy_timeout')->fetchColumn());
    }

    public function testConnectionRegistersUnicodeCaseFoldFunction(): void
    {
        $connection = new DatabaseConnection('sqlite::memory:');

        self::assertSame(
            'ärger éclair strasse',
            $connection->query("SELECT smolcms_unicode_fold('Ärger Éclair Straße')")->fetchColumn(),
        );
    }

    public function testWriteTransactionTakesTheWriteLockBeforeReading(): void
    {
        $this->connection->exec('CREATE TABLE counter (value INTEGER NOT NULL)');
        $this->connection->exec('INSERT INTO counter (value) VALUES (0)');

        self::assertTrue($this->connection->beginTransaction());
        self::assertSame(0, (int)$this->connection->query('SELECT value FROM counter')->fetchColumn());

        $other = new PDO('sqlite:' . $this->databaseFile);
        $other->exec('PRAGMA busy_timeout = 0');

        try {
            $other->exec('INSERT INTO counter (value) VALUES (1)');
            self::fail('The concurrent connection acquired the write lock during an immediate transaction.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('database is locked', $exception->getMessage());
        } finally {
            $this->connection->rollBack();
        }
    }

    public function testReadThenWriteSucceedsWhenAnotherConnectionCommitsConcurrently(): void
    {
        $this->connection->exec('CREATE TABLE counter (value INTEGER NOT NULL)');
        $this->connection->exec('INSERT INTO counter (value) VALUES (0)');

        $writerCode = <<<'PHP'
declare(strict_types=1);
$pdo = new PDO('sqlite:' . $argv[1]);
$pdo->exec('PRAGMA busy_timeout = 10000');
$pdo->exec('BEGIN IMMEDIATE');
$pdo->exec('UPDATE counter SET value = value + 1');
echo "locked\n";
fflush(STDOUT);
usleep(300000);
$pdo->exec('COMMIT');
echo "committed\n";
fflush(STDOUT);
PHP;

        $process = proc_open(
            [PHP_BINARY, '-r', $writerCode, $this->databaseFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        try {
            self::assertSame("locked\n", fgets($pipes[1]));

            // BEGIN IMMEDIATE waits for the writer instead of starting a read
            // snapshot that could no longer be upgraded after the writer commits.
            self::assertTrue($this->connection->beginTransaction());
            self::assertSame(1, (int)$this->connection->query('SELECT value FROM counter')->fetchColumn());
            self::assertSame("committed\n", fgets($pipes[1]));

            $this->connection->exec('UPDATE counter SET value = value + 1');
            self::assertTrue($this->connection->commit());
            self::assertSame(2, (int)$this->connection->query('SELECT value FROM counter')->fetchColumn());
        } finally {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($process);
            proc_close($process);
        }
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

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
        self::assertSame('wal', strtolower((string)$this->connection->query('PRAGMA journal_mode')->fetchColumn()));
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
}

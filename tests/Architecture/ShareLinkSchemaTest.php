<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use PDOException;
use SmolCms\TestUtils\SimpleTestCase;

class ShareLinkSchemaTest extends SimpleTestCase
{
    private const string MIGRATION = '2026-12-28_23-45-00__add_share_link_table.sql';

    public function testConsolidatedInitDefinesShareLinkColumnsConstraintsAndIndexes(): void
    {
        $pdo = $this->createDatabase();

        self::assertSame(
            [
                'id',
                'public_id',
                'owner_id',
                'page_key',
                'parameters',
                'secret',
                'name',
                'created_at',
                'expires_at',
                'last_used_at',
                'use_count',
            ],
            $this->columnNames($pdo, 'share_link'),
        );

        $expectedTypes = [
            'public_id' => ['VARCHAR(32)', 1],
            'owner_id' => ['INTEGER', 1],
            'page_key' => ['VARCHAR(64)', 1],
            'parameters' => ['TEXT', 1],
            'secret' => ['VARCHAR(64)', 1],
            'name' => ['VARCHAR(100)', 0],
            'created_at' => ['DATETIME', 1],
            'expires_at' => ['DATETIME', 0],
            'last_used_at' => ['DATETIME', 0],
            'use_count' => ['INTEGER', 1],
        ];
        foreach ($expectedTypes as $column => [$type, $notNull]) {
            $info = $this->columnInfo($pdo, 'share_link', $column);
            self::assertSame($type, $info['type'], "Unexpected type for share_link.$column");
            self::assertSame($notNull, (int)$info['notnull'], "Unexpected nullability for share_link.$column");
        }
        self::assertSame('0', (string)$this->columnInfo($pdo, 'share_link', 'use_count')['dflt_value']);

        $indexes = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'index' "
            . "AND name IN ('idx_share_link_owner', 'idx_share_link_owner_page') ORDER BY name"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(
            ['idx_share_link_owner', 'idx_share_link_owner_page'],
            $indexes,
        );
        self::assertSame(
            ['owner_id'],
            $pdo->query('PRAGMA index_info("idx_share_link_owner")')->fetchAll(PDO::FETCH_ASSOC)
                |> array_column(?, 'name'),
        );
        self::assertSame(
            ['owner_id', 'page_key'],
            $pdo->query('PRAGMA index_info("idx_share_link_owner_page")')->fetchAll(PDO::FETCH_ASSOC)
                |> array_column(?, 'name'),
        );

        $ownerForeignKey = $this->findForeignKey($pdo, 'share_link', 'owner_id');
        self::assertNotNull($ownerForeignKey);
        self::assertSame('user', $ownerForeignKey['table']);
        self::assertSame('id', $ownerForeignKey['to']);
        self::assertSame('CASCADE', $ownerForeignKey['on_delete']);
    }

    public function testMysqlReferenceMatchesShareLinkSchema(): void
    {
        $mysql = file_get_contents(ROOT_DIR . '/private/init/init.sql');
        self::assertIsString($mysql);

        self::assertStringContainsString('CREATE TABLE share_link', $mysql);
        self::assertStringContainsString('public_id    VARCHAR(32) NOT NULL UNIQUE KEY', $mysql);
        self::assertStringContainsString('owner_id     INT UNSIGNED NOT NULL', $mysql);
        self::assertStringContainsString('page_key     VARCHAR(64) NOT NULL', $mysql);
        self::assertStringContainsString('parameters   TEXT NOT NULL', $mysql);
        self::assertStringContainsString('secret       VARCHAR(64) NOT NULL', $mysql);
        self::assertStringContainsString('name         VARCHAR(100) NULL', $mysql);
        self::assertStringContainsString('created_at   DATETIME NOT NULL', $mysql);
        self::assertStringContainsString('expires_at   DATETIME NULL', $mysql);
        self::assertStringContainsString('last_used_at DATETIME NULL', $mysql);
        self::assertStringContainsString('use_count    INT NOT NULL DEFAULT 0 CHECK (use_count >= 0)', $mysql);
        self::assertStringContainsString(
            'CONSTRAINT fk_share_link_owner FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE CASCADE',
            $mysql,
        );
        self::assertStringContainsString('KEY idx_share_link_owner (owner_id)', $mysql);
        self::assertStringContainsString('KEY idx_share_link_owner_page (owner_id, page_key)', $mysql);
    }

    public function testUseCountDefaultsToZeroAndRejectsNegativeValues(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);

        $pdo->exec(
            "INSERT INTO share_link "
            . "(public_id, owner_id, page_key, parameters, secret, created_at) VALUES "
            . "('" . str_repeat('1', 32) . "', 1, 'expense_calculator', '{\"calculation\":\"5\"}', "
            . "'" . str_repeat('2', 64) . "', '2026-12-28 12:00:00')"
        );
        self::assertSame(
            0,
            (int)$pdo->query('SELECT use_count FROM share_link')->fetchColumn(),
        );

        try {
            $this->insertShareLink($pdo, 1, [
                'public_id' => str_repeat('3', 32),
                'use_count' => -1,
            ]);
            self::fail('A negative use_count must be rejected.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('CHECK constraint failed', $exception->getMessage());
        }
    }

    public function testPublicIdMustBeUnique(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);
        $this->insertShareLink($pdo, 1, ['public_id' => str_repeat('a', 32)]);

        try {
            $this->insertShareLink($pdo, 1, ['public_id' => str_repeat('a', 32)]);
            self::fail('Duplicate public_id values must be rejected.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('UNIQUE constraint failed: share_link.public_id', $exception->getMessage());
        }
    }

    public function testOwnerForeignKeyCascadesAndRejectsOrphanRows(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);
        $this->insertShareLink($pdo, 1, ['public_id' => str_repeat('a', 32)]);

        try {
            $this->insertShareLink($pdo, 999, ['public_id' => str_repeat('b', 32)]);
            self::fail('A missing owner must be rejected by the foreign key.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
        }

        $pdo->exec('DELETE FROM user WHERE id = 1');
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM share_link')->fetchColumn());
    }

    public function testForwardMigrationCreatesShareLinkTableAndIndexesIdempotently(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec('DROP TABLE share_link');

        $migration = file_get_contents(ROOT_DIR . '/private/sql/' . self::MIGRATION);
        self::assertIsString($migration);
        $pdo->exec($migration);
        $pdo->exec($migration);

        self::assertSame(
            [
                'id',
                'public_id',
                'owner_id',
                'page_key',
                'parameters',
                'secret',
                'name',
                'created_at',
                'expires_at',
                'last_used_at',
                'use_count',
            ],
            $this->columnNames($pdo, 'share_link'),
        );
        self::assertSame(
            ['idx_share_link_owner', 'idx_share_link_owner_page'],
            $pdo->query(
                "SELECT name FROM sqlite_master WHERE type = 'index' "
                . "AND name IN ('idx_share_link_owner', 'idx_share_link_owner_page') ORDER BY name"
            )->fetchAll(PDO::FETCH_COLUMN),
        );

        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);
        $this->insertShareLink($pdo, 1, ['public_id' => str_repeat('a', 32)]);
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM share_link')->fetchColumn());

        try {
            $this->insertShareLink($pdo, 1, [
                'public_id' => str_repeat('b', 32),
                'use_count' => -1,
            ]);
            self::fail('The migrated schema must enforce the use_count CHECK constraint.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('CHECK constraint failed', $exception->getMessage());
        }
    }

    private function createDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sql = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        self::assertIsString($sql);
        $pdo->exec($sql);
        return $pdo;
    }

    /**
     * @return list<string>
     */
    private function columnNames(PDO $pdo, string $table): array
    {
        return $pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC)
            |> array_column(?, 'name');
    }

    /**
     * @return array<string, mixed>
     */
    private function columnInfo(PDO $pdo, string $table, string $column): array
    {
        foreach ($pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC) as $info) {
            if (($info['name'] ?? null) === $column) {
                return $info;
            }
        }
        self::fail("Missing column $table.$column");
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findForeignKey(PDO $pdo, string $table, string $column): ?array
    {
        foreach ($pdo->query('PRAGMA foreign_key_list("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC) as $foreignKey) {
            if (($foreignKey['from'] ?? null) === $column) {
                return $foreignKey;
            }
        }
        return null;
    }

    private function insertUser(PDO $pdo, int $id): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO user (id, login_name, password, display_name, state, register_date, access_level) '
            . 'VALUES (:id, :login_name, :password, :display_name, :state, :register_date, :access_level)'
        );
        self::assertNotFalse($statement);
        $statement->execute([
            'id' => $id,
            'login_name' => 'share-link-schema-user-' . $id,
            'password' => 'hash',
            'display_name' => 'Share Link Schema User ' . $id,
            'state' => 'active',
            'register_date' => '2026-12-28 00:00:00',
            'access_level' => 10,
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function insertShareLink(PDO $pdo, int $ownerId, array $overrides = []): void
    {
        $row = array_merge([
            'public_id' => str_repeat('a', 32),
            'owner_id' => $ownerId,
            'page_key' => 'expense_calculator',
            'parameters' => '{"calculation":"5"}',
            'secret' => str_repeat('b', 64),
            'name' => null,
            'created_at' => '2026-12-28 12:00:00',
            'expires_at' => null,
            'last_used_at' => null,
            'use_count' => 0,
        ], $overrides);
        $statement = $pdo->prepare(
            'INSERT INTO share_link '
            . '(public_id, owner_id, page_key, parameters, secret, name, created_at, expires_at, last_used_at, use_count) '
            . 'VALUES '
            . '(:public_id, :owner_id, :page_key, :parameters, :secret, :name, :created_at, :expires_at, '
            . ':last_used_at, :use_count)'
        );
        self::assertNotFalse($statement);
        foreach ($row as $name => $value) {
            $statement->bindValue(
                ':' . $name,
                $value,
                match (true) {
                    $value === null => PDO::PARAM_NULL,
                    is_int($value) => PDO::PARAM_INT,
                    default => PDO::PARAM_STR,
                },
            );
        }
        $statement->execute();
    }
}

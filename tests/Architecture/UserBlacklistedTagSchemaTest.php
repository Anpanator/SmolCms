<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use PDOException;
use SmolCms\TestUtils\SimpleTestCase;

class UserBlacklistedTagSchemaTest extends SimpleTestCase
{
    private const string MIGRATION = '2026-12-31_21-40-08__add_user_blacklisted_tags.sql';

    public function testConsolidatedSchemaDefinesBlacklistedTagsWithConstraintsAndCascade(): void
    {
        $pdo = $this->createInitializedDatabase();
        $this->insertUser($pdo);

        self::assertSame(
            ['id', 'user_id', 'tag_name', 'position'],
            $pdo->query('PRAGMA table_info("user_blacklisted_tag")')->fetchAll(PDO::FETCH_ASSOC)
                |> array_column(?, 'name'),
        );

        $pdo->exec(
            "INSERT INTO user_blacklisted_tag (user_id, tag_name, position) "
            . "VALUES (1, 'rating: hardcore', 0), (1, 'ai generated', 5)"
        );
        self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM user_blacklisted_tag')->fetchColumn());

        try {
            $pdo->exec("INSERT INTO user_blacklisted_tag (user_id, tag_name, position) VALUES (1, 'AI GENERATED', 1)");
            self::fail('The schema must reject case-insensitive duplicate blacklisted tags per user.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        }

        try {
            $pdo->exec("INSERT INTO user_blacklisted_tag (user_id, tag_name, position) VALUES (1, 'other', 6)");
            self::fail('The schema must reject more than six blacklisted positions per user.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('CHECK constraint failed', $exception->getMessage());
        }

        $pdo->exec('DELETE FROM user WHERE id = 1');
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM user_blacklisted_tag')->fetchColumn());

        $mysql = file_get_contents(ROOT_DIR . '/private/init/init.sql');
        self::assertIsString($mysql);
        self::assertStringContainsString('CREATE TABLE user_blacklisted_tag', $mysql);
        self::assertStringContainsString('KEY idx_user_blacklisted_tag_user (user_id, position)', $mysql);
        self::assertStringContainsString(
            'CONSTRAINT fk_user_blacklisted_tag_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE',
            $mysql,
        );
    }

    public function testForwardMigrationCreatesTheBlacklistedTagTable(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(
            'CREATE TABLE user ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'login_name VARCHAR(255) NOT NULL UNIQUE, '
            . 'password VARCHAR(128) NOT NULL, '
            . 'display_name VARCHAR(255) NOT NULL, '
            . 'state TEXT NOT NULL, '
            . 'register_date DATETIME NOT NULL, '
            . 'last_login_date DATETIME NULL, '
            . 'access_level INTEGER NOT NULL, '
            . 'logout_generation INTEGER NOT NULL DEFAULT 0, '
            . "theme TEXT NOT NULL DEFAULT 'light')"
        );
        $this->insertUser($pdo);

        $migration = file_get_contents(ROOT_DIR . '/private/sql/' . self::MIGRATION);
        self::assertIsString($migration);
        $pdo->exec($migration);
        $pdo->exec($migration);

        $pdo->exec(
            "INSERT INTO user_blacklisted_tag (user_id, tag_name, position) "
            . "VALUES (1, 'rating: hardcore', 0)"
        );
        self::assertSame(
            'rating: hardcore',
            $pdo->query('SELECT tag_name FROM user_blacklisted_tag WHERE user_id = 1')->fetchColumn(),
        );
        $plan = $pdo->query(
            'EXPLAIN QUERY PLAN SELECT tag_name FROM user_blacklisted_tag WHERE user_id = 1 ORDER BY position'
        )->fetchAll(PDO::FETCH_ASSOC);
        $planText = $plan
            |> array_column(?, 'detail')
            |> implode("\n", ?);
        self::assertStringContainsString('USING INDEX', $planText);
    }

    private function createInitializedDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $schema = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        self::assertIsString($schema);
        $pdo->exec($schema);
        return $pdo;
    }

    private function insertUser(PDO $pdo): void
    {
        $pdo->exec(
            "INSERT INTO user (id, login_name, password, display_name, state, register_date, access_level) "
            . "VALUES (1, 'blacklist-schema-user', 'hash', 'Blacklist Schema User', 'active', "
            . "'2026-12-31 00:00:00', 100)"
        );
    }
}

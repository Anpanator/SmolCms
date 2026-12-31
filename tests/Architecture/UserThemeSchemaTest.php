<?php
declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use PDOException;
use SmolCms\TestUtils\SimpleTestCase;

class UserThemeSchemaTest extends SimpleTestCase
{
    private const string MIGRATION = '2026-12-20_03-00-00__add_user_theme.sql';

    public function testConsolidatedInitDefaultsToLightAndEnforcesTheAllowedValues(): void
    {
        $pdo = $this->createInitializedDatabase();
        $this->insertLegacyUser($pdo);

        self::assertSame('light', $pdo->query('SELECT theme FROM user WHERE id = 1')->fetchColumn());
        $theme = $this->columnInfo($pdo, 'theme');
        self::assertSame(1, (int)$theme['notnull']);
        self::assertSame("'light'", (string)$theme['dflt_value']);

        $pdo->exec("UPDATE user SET theme = 'dark' WHERE id = 1");
        self::assertSame('dark', $pdo->query('SELECT theme FROM user WHERE id = 1')->fetchColumn());
        $this->assertInvalidThemeRejected($pdo);

        $mysql = file_get_contents(ROOT_DIR . '/private/init/init.sql');
        self::assertIsString($mysql);
        self::assertStringContainsString(
            "theme           ENUM ('light', 'dark') NOT NULL DEFAULT 'light'",
            $mysql,
        );
    }

    public function testForwardMigrationAddsTheSameDefaultToExistingRows(): void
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
            . 'logout_generation INTEGER NOT NULL DEFAULT 0)'
        );
        $this->insertLegacyUser($pdo);

        $migration = file_get_contents(ROOT_DIR . '/private/sql/' . self::MIGRATION);
        self::assertIsString($migration);
        $pdo->exec($migration);

        self::assertSame('light', $pdo->query('SELECT theme FROM user WHERE id = 1')->fetchColumn());
        $theme = $this->columnInfo($pdo, 'theme');
        self::assertSame(1, (int)$theme['notnull']);
        self::assertSame("'light'", (string)$theme['dflt_value']);
        $pdo->exec("UPDATE user SET theme = 'dark' WHERE id = 1");
        self::assertSame('dark', $pdo->query('SELECT theme FROM user WHERE id = 1')->fetchColumn());
        $this->assertInvalidThemeRejected($pdo);
    }

    private function createInitializedDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $schema = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        self::assertIsString($schema);
        $pdo->exec($schema);
        return $pdo;
    }

    private function insertLegacyUser(PDO $pdo): void
    {
        $pdo->exec(
            "INSERT INTO user (id, login_name, password, display_name, state, register_date, access_level) "
            . "VALUES (1, 'theme-schema-user', 'hash', 'Theme Schema User', 'active', "
            . "'2026-12-20 00:00:00', 100)"
        );
    }

    /** @return array<string, mixed> */
    private function columnInfo(PDO $pdo, string $column): array
    {
        foreach ($pdo->query('PRAGMA table_info("user")')->fetchAll(PDO::FETCH_ASSOC) as $info) {
            if (($info['name'] ?? null) === $column) {
                return $info;
            }
        }
        self::fail("Missing user.$column");
    }

    private function assertInvalidThemeRejected(PDO $pdo): void
    {
        try {
            $pdo->exec("UPDATE user SET theme = 'sepia' WHERE id = 1");
            self::fail('The schema must reject themes outside light and dark.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('CHECK constraint failed', $exception->getMessage());
        }
    }
}

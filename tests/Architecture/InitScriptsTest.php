<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use SmolCms\TestUtils\SimpleTestCase;

/**
 * Verifies the consolidated initialization scripts and deleted historical
 * migration files. SQLite is the only runtime driver; init.sql is a MySQL 8
 * reference script kept in sync with the SQLite schema and seed data.
 */
class InitScriptsTest extends SimpleTestCase
{
    public function testMysqlReferenceInitScriptCoversConsolidatedSchemaAndSeed(): void
    {
        $sqlite = $this->createSqliteDatabase();
        $mysql = file_get_contents(ROOT_DIR . '/private/init/init.sql');
        self::assertIsString($mysql);

        self::assertStringContainsString("CREATE SCHEMA smolcms\n    DEFAULT CHARACTER SET utf8mb4", $mysql);
        self::assertStringContainsString('USE smolcms;', $mysql);

        $mysqlTables = $this->parseMysqlTables($mysql);
        $sqliteTableNames = $sqlite->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        )->fetchAll(PDO::FETCH_COLUMN);
        $mysqlTableNames = array_keys($mysqlTables);
        sort($mysqlTableNames);
        self::assertSame($sqliteTableNames, $mysqlTableNames);

        foreach ($sqliteTableNames as $table) {
            $columns = $sqlite->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($columns as $column) {
                $name = (string)$column['name'];
                // MySQL reserved words such as `interval` may be backtick-quoted.
                self::assertMatchesRegularExpression(
                    '/^\s*`?' . preg_quote($name, '/') . '`?\s+/m',
                    $mysqlTables[$table],
                    "Missing column $table.$name in init.sql",
                );
            }
            self::assertMatchesRegularExpression(
                '/\bENGINE\s*=\s*InnoDB\b/i',
                $this->mysqlTableBlock($mysql, $table),
                "Table $table must use InnoDB in init.sql",
            );
        }

        $sqliteIndexes = $sqlite->query(
            "SELECT name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($sqliteIndexes as $index) {
            self::assertMatchesRegularExpression(
                '/\b' . preg_quote((string)$index, '/') . '\b/',
                $mysql,
                "Missing index $index in init.sql",
            );
        }

        self::assertStringContainsString('last_used_at DATETIME NULL', $mysql);
        self::assertStringContainsString('expires_at   DATETIME NULL', $mysql);
        self::assertStringContainsString(
            'CONSTRAINT fk_api_key_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE',
            $mysql,
        );
        self::assertStringContainsString('deleted_at', $mysqlTables['image']);
        self::assertStringContainsString(
            'CONSTRAINT fk_image_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE',
            $mysql,
        );
        self::assertStringContainsString('user_id     INT UNSIGNED NULL', $mysqlTables['audit_log']);
        self::assertStringContainsString(
            'CONSTRAINT fk_audit_log_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL',
            $mysql,
        );
        self::assertArrayHasKey('rate_limit', $mysqlTables);
        self::assertStringContainsString('revision    INT UNSIGNED NOT NULL DEFAULT 1', $mysqlTables['task']);
        self::assertStringContainsString(
            'mandatory_kind VARCHAR(16) GENERATED ALWAYS AS (IF(kind = \'custom\', NULL, CONCAT(kind))) STORED',
            $mysqlTables['project_state'],
        );
        self::assertStringContainsString(
            'UNIQUE KEY idx_project_state_mandatory_kind (project_id, mandatory_kind)',
            $mysqlTables['project_state'],
        );
        self::assertStringContainsString(
            'UNIQUE KEY idx_project_task_short (task_short)',
            $mysqlTables['project'],
        );
        self::assertStringContainsString(
            'UNIQUE KEY idx_project_task_project_id_value (project_id_value)',
            $mysqlTables['project_task'],
        );
        self::assertStringContainsString(
            "INSERT IGNORE INTO tag_category (name) VALUES ('General'), ('Artist'), ('Copyright');",
            $mysql,
        );
        self::assertStringContainsString(
            "INSERT IGNORE INTO tag (name, category_id)\nSELECT 'tagme', id FROM tag_category WHERE name = 'General';",
            $mysql,
        );

        foreach (['AUTOINCREMENT', 'INSERT OR IGNORE', 'COLLATE NOCASE', 'PRAGMA', 'WHERE kind <>', 'sqlite'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $mysql, "init.sql must not contain SQLite-only syntax: $forbidden");
        }
    }

    private function createSqliteDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sql = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        self::assertIsString($sql);
        $pdo->exec($sql);
        return $pdo;
    }

    /**
     * @return array<string, string>
     */
    private function parseMysqlTables(string $sql): array
    {
        $matchCount = preg_match_all(
            '/^CREATE TABLE\s+(\w+)\s*\(\n(.*?)\n\) ENGINE = InnoDB;/ms',
            $sql,
            $matches,
            PREG_SET_ORDER,
        );
        self::assertIsInt($matchCount);
        self::assertGreaterThan(0, $matchCount);
        $tables = [];
        foreach ($matches as $match) {
            $tables[$match[1]] = $match[2];
        }
        return $tables;
    }

    private function mysqlTableBlock(string $sql, string $table): string
    {
        $matched = preg_match(
            '/^CREATE TABLE\s+' . preg_quote($table, '/') . '\s*\(\n.*?\n\) ENGINE = \w+;/ms',
            $sql,
            $match,
        );
        self::assertSame(1, $matched, "Missing CREATE TABLE block for $table in init.sql");
        return $match[0];
    }
}

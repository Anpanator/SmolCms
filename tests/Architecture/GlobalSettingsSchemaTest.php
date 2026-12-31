<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use PDOException;
use SmolCms\TestUtils\SimpleTestCase;

class GlobalSettingsSchemaTest extends SimpleTestCase
{
    private const string MIGRATION = '2026-12-24_21-24-31__add_global_settings_table.sql';

    public function testConsolidatedInitIncludesGlobalSettingTableAndUniqueKey(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $schema = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        self::assertIsString($schema);
        $pdo->exec($schema);

        $columns = $pdo->query('PRAGMA table_info("global_setting")')->fetchAll(PDO::FETCH_ASSOC)
            |> array_column(?, 'name');
        self::assertSame(['id', 'setting_key', 'setting_value'], $columns);

        $pdo->exec(
            "INSERT INTO global_setting (setting_key, setting_value) VALUES ('audit_log_retention_months', '6')"
        );
        self::assertSame(
            '6',
            $pdo->query(
                "SELECT setting_value FROM global_setting WHERE setting_key = 'audit_log_retention_months'"
            )->fetchColumn(),
        );

        try {
            $pdo->exec(
                "INSERT INTO global_setting (setting_key, setting_value) VALUES ('audit_log_retention_months', '9')"
            );
            self::fail('Duplicate global setting keys must be rejected.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        }

        $mysql = file_get_contents(ROOT_DIR . '/private/init/init.sql');
        self::assertIsString($mysql);
        self::assertStringContainsString('CREATE TABLE global_setting', $mysql);
        self::assertStringContainsString('setting_key   VARCHAR(100) NOT NULL', $mysql);
        self::assertStringContainsString('setting_value TEXT         NOT NULL', $mysql);
    }

    public function testForwardMigrationCreatesTheGlobalSettingTable(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $migration = file_get_contents(ROOT_DIR . '/private/sql/' . self::MIGRATION);
        self::assertIsString($migration);

        $pdo->exec($migration);
        $pdo->exec($migration);

        $pdo->exec(
            "INSERT INTO global_setting (setting_key, setting_value) VALUES ('audit_log_retention_months', '6')"
        );
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM global_setting')->fetchColumn());
    }
}

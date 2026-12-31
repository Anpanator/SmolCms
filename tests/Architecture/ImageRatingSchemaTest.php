<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use PDOException;
use SmolCms\TestUtils\SimpleTestCase;

class ImageRatingSchemaTest extends SimpleTestCase
{
    private const string MIGRATION = '2026-12-31_08-32-35__add_image_rating.sql';

    public function testConsolidatedInitDefinesNullableRatingConstraintAndIndex(): void
    {
        $pdo = $this->createDatabase();
        $column = $this->columnInfo($pdo, 'rating');
        self::assertSame('TEXT', $column['type']);
        self::assertSame(0, (int)$column['notnull']);
        self::assertNull($column['dflt_value']);

        self::assertSame(
            ['rating', 'upload_date', 'id'],
            $pdo->query('PRAGMA index_info("idx_image_rating_upload_date")')->fetchAll(PDO::FETCH_ASSOC)
                |> array_column(?, 'name'),
        );

        $insert = $pdo->prepare(
            'INSERT INTO image (user_id, upload_date, rating, checksum, original_extension) '
            . 'VALUES (1, :upload_date, :rating, :checksum, :extension)'
        );
        $pdo->exec(
            "INSERT INTO user (id, login_name, password, display_name, state, register_date, access_level) "
            . "VALUES (1, 'rating-schema', 'hash', 'Rating Schema', 'active', '2026-12-31 00:00:00', 100)"
        );
        foreach ([null, 'safe', 'questionable', 'nudity', 'hardcore'] as $index => $rating) {
            $insert->execute([
                'upload_date' => sprintf('2026-12-31 00:00:%02d', $index),
                'rating' => $rating,
                'checksum' => hash('sha256', 'rating-schema-' . $index),
                'extension' => 'png',
            ]);
        }
        self::assertSame(5, (int)$pdo->query('SELECT COUNT(*) FROM image')->fetchColumn());

        try {
            $insert->execute([
                'upload_date' => '2026-12-31 01:00:00',
                'rating' => 'explicit',
                'checksum' => hash('sha256', 'rating-schema-invalid'),
                'extension' => 'png',
            ]);
            self::fail('The schema must reject ratings outside the allowed values.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('CHECK constraint failed', $exception->getMessage());
        }
    }

    public function testMysqlReferenceIncludesRatingColumnAndIndex(): void
    {
        $mysql = file_get_contents(ROOT_DIR . '/private/init/init.sql');
        self::assertIsString($mysql);

        self::assertStringContainsString(
            "rating             ENUM ('safe', 'questionable', 'nudity', 'hardcore') NULL,",
            $mysql,
        );
        self::assertStringContainsString(
            'KEY idx_image_rating_upload_date (rating, upload_date DESC, id DESC),',
            $mysql,
        );
    }

    public function testForwardMigrationAddsNullableRatingAndIndexToExistingRows(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(
            'CREATE TABLE image ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'upload_date DATETIME NOT NULL)'
        );
        $pdo->exec("INSERT INTO image (upload_date) VALUES ('2026-12-31 00:00:00')");

        $migration = file_get_contents(ROOT_DIR . '/private/sql/' . self::MIGRATION);
        self::assertIsString($migration);
        $pdo->exec($migration);

        $column = $this->columnInfo($pdo, 'rating');
        self::assertSame('TEXT', $column['type']);
        self::assertSame(0, (int)$column['notnull']);
        self::assertNull($pdo->query('SELECT rating FROM image WHERE id = 1')->fetchColumn());
        self::assertSame(
            ['rating', 'upload_date', 'id'],
            $pdo->query('PRAGMA index_info("idx_image_rating_upload_date")')->fetchAll(PDO::FETCH_ASSOC)
                |> array_column(?, 'name'),
        );

        foreach (['safe', 'questionable', 'nudity', 'hardcore'] as $rating) {
            $statement = $pdo->prepare('UPDATE image SET rating = :rating WHERE id = 1');
            $statement->execute(['rating' => $rating]);
            self::assertSame($rating, $pdo->query('SELECT rating FROM image WHERE id = 1')->fetchColumn());
        }

        try {
            $pdo->exec("UPDATE image SET rating = 'explicit' WHERE id = 1");
            self::fail('The migrated schema must reject ratings outside the allowed values.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('CHECK constraint failed', $exception->getMessage());
        }

        $plan = $pdo->query(
            "EXPLAIN QUERY PLAN SELECT id FROM image WHERE rating = 'safe' "
            . 'ORDER BY upload_date DESC, id DESC LIMIT 20'
        )->fetchAll(PDO::FETCH_ASSOC);
        $planText = $plan
            |> array_column(?, 'detail')
            |> implode("\n", ?);
        self::assertStringContainsString('idx_image_rating_upload_date', $planText);
        self::assertStringNotContainsString('TEMP B-TREE', $planText);
    }

    private function createDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $schema = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        self::assertIsString($schema);
        $pdo->exec($schema);
        return $pdo;
    }

    /** @return array<string, mixed> */
    private function columnInfo(PDO $pdo, string $column): array
    {
        foreach ($pdo->query('PRAGMA table_info("image")')->fetchAll(PDO::FETCH_ASSOC) as $info) {
            if (($info['name'] ?? null) === $column) {
                return $info;
            }
        }
        self::fail("Missing image.$column");
    }
}

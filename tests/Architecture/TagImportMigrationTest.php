<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class TagImportMigrationTest extends FunctionalTestCase
{
    private const int IMPORTED_TAG_COUNT = 6086;

    #[Autowire]
    private PDO $pdo;

    public function testSqliteSeedContainsSanitizedUniqueTagStatements(): void
    {
        $seedSql = file_get_contents(ROOT_DIR . '/private/init/import_tags.sql');
        $initSql = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        self::assertIsString($seedSql);
        self::assertIsString($initSql);

        $tags = $this->assertSanitizedImportedTagSeed($seedSql, 'INSERT OR IGNORE INTO tag');
        self::assertStringContainsString(
            "INSERT OR IGNORE INTO tag_category (name) VALUES ('General'), ('Artist'), ('Copyright');",
            $initSql,
        );
        self::assertStringContainsString(
            "INSERT OR IGNORE INTO tag (name, category_id)\nSELECT 'tagme', id FROM tag_category WHERE name = 'General';",
            $initSql,
        );
        self::assertStringNotContainsString(
            'INSERT OR IGNORE INTO tag (name, category_id) VALUES',
            $initSql,
            'Imported reference tags must stay in import_tags.sql.',
        );
        self::assertCount(self::IMPORTED_TAG_COUNT, $tags);
    }

    public function testMysqlReferenceSeedMatchesSqliteTagSeed(): void
    {
        $sqliteSql = file_get_contents(ROOT_DIR . '/private/init/import_tags.sql');
        $mysqlSql = file_get_contents(ROOT_DIR . '/private/init/init.sql');
        self::assertIsString($sqliteSql);
        self::assertIsString($mysqlSql);

        $sqliteTags = $this->assertSanitizedImportedTagSeed($sqliteSql, 'INSERT OR IGNORE INTO tag');
        $mysqlTags = $this->assertSanitizedImportedTagSeed($mysqlSql, 'INSERT IGNORE INTO tag');
        self::assertSame($sqliteTags, $mysqlTags);
        self::assertStringContainsString(
            "INSERT IGNORE INTO tag_category (name) VALUES ('General'), ('Artist'), ('Copyright');",
            $mysqlSql,
        );
        self::assertStringContainsString(
            "INSERT IGNORE INTO tag (name, category_id)\nSELECT 'tagme', id FROM tag_category WHERE name = 'General';",
            $mysqlSql,
        );
    }

    public function testTagSeedIsIdempotentAgainstFreshInstallSchema(): void
    {
        $sql = file_get_contents(ROOT_DIR . '/private/init/import_tags.sql');
        self::assertIsString($sql);
        $matchCount = preg_match_all(
            '/^INSERT OR IGNORE INTO tag \(name, category_id\) VALUES .*;$/m',
            $sql,
            $matches,
        );
        self::assertSame(self::IMPORTED_TAG_COUNT, $matchCount);
        $seedSql = "INSERT OR IGNORE INTO tag_category (name) VALUES ('General'), ('Artist'), ('Copyright');\n"
            . "INSERT OR IGNORE INTO tag (name, category_id)\n"
            . "SELECT 'tagme', id FROM tag_category WHERE name = 'General';\n"
            . implode("\n", $matches[0]);

        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());
        $this->pdo->exec($seedSql);
        self::assertSame(6087, (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());
        $this->pdo->exec($seedSql);

        self::assertSame(6087, (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());
        self::assertSame(3, (int)$this->pdo->query('SELECT COUNT(*) FROM tag_category')->fetchColumn());
        self::assertSame(
            1,
            (int)$this->pdo->query("SELECT COUNT(*) FROM tag WHERE name = 'tagme'")->fetchColumn(),
        );
    }

    /**
     * @return array<string, string> Lower-case tag name to category name.
     */
    private function assertSanitizedImportedTagSeed(string $sql, string $insertPrefix): array
    {
        $pattern = '/^' . preg_quote($insertPrefix, '/')
            . " \\(name, category_id\\) VALUES \\('((?:''|[^'\\r\\n])*)', \\(SELECT id FROM tag_category WHERE name = '(Artist|General)'\\)\\);$/m";
        $matchCount = preg_match_all($pattern, $sql, $matches, PREG_SET_ORDER);
        self::assertSame(self::IMPORTED_TAG_COUNT, $matchCount);
        self::assertSame(
            self::IMPORTED_TAG_COUNT,
            substr_count($sql, $insertPrefix . ' (name, category_id) VALUES'),
        );

        $seen = [];
        $categoryCounts = ['Artist' => 0, 'General' => 0];
        foreach ($matches as $match) {
            $name = str_replace("''", "'", $match[1]);
            $categoryCounts[$match[2]]++;
            self::assertNotSame('', $name);
            self::assertSame(trim($name), $name);
            self::assertSame($name, mb_strtolower($name, 'UTF-8'), 'Imported tag names must be lowercase.');
            self::assertStringNotContainsString('[', $name);
            self::assertStringNotContainsString(']', $name);
            self::assertStringNotContainsString('_', $name);
            self::assertNotSame('tagme', mb_strtolower($name, 'UTF-8'));
            $key = mb_strtolower($name, 'UTF-8');
            self::assertArrayNotHasKey($key, $seen, "Duplicate imported tag: $name");
            $seen[$key] = $match[2];
        }
        self::assertSame(['Artist' => 1536, 'General' => 4550], $categoryCounts);
        self::assertContains('#compass', array_map(
            static fn(array $match): string => str_replace("''", "'", $match[1]),
            $matches,
        ));
        self::assertContains('(arknights)', array_map(
            static fn(array $match): string => str_replace("''", "'", $match[1]),
            $matches,
        ));
        self::assertContains('.live', array_map(
            static fn(array $match): string => str_replace("''", "'", $match[1]),
            $matches,
        ));
        self::assertContains('04 (artery gear fusion)', array_map(
            static fn(array $match): string => str_replace("''", "'", $match[1]),
            $matches,
        ));

        return $seen;
    }
}

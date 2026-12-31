<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

/**
 * Guards the fast per-test schema reset.
 *
 * The consolidated schema keeps the base seeds, while the 6,086 imported
 * reference tags live in the separate import_tags.sql that `--init-db` loads
 * by default. Rebuilding that seed for every functional test made the suite
 * roughly five times slower. The reset must stay on the fast schema, and the
 * opt-in helper must restore the complete production seed.
 */
class FunctionalTestSchemaResetTest extends FunctionalTestCase
{
    #[Autowire]
    private PDO $pdo;

    public function testPerTestResetLoadsTheSchemaAndBaseSeedsOnly(): void
    {
        self::assertSame(
            ['Artist', 'Copyright', 'General'],
            $this->pdo->query('SELECT name FROM tag_category ORDER BY name')->fetchAll(PDO::FETCH_COLUMN),
        );
        self::assertSame(
            ['tagme'],
            $this->pdo->query('SELECT name FROM tag ORDER BY name')->fetchAll(PDO::FETCH_COLUMN),
        );
        self::assertSame(
            0,
            (int)$this->pdo->query("SELECT COUNT(*) FROM tag WHERE name = 'zwei ii'")->fetchColumn(),
        );
    }

    public function testImportedTagSeedCanBeLoadedOnDemandAndIsIdempotent(): void
    {
        self::loadImportedTagSeed();
        self::assertSame(6087, (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());
        self::assertSame(
            ['Artist' => 1536, 'Copyright' => 0, 'General' => 4551],
            $this->pdo->query(
                'SELECT c.name, COUNT(t.id) AS total FROM tag_category AS c '
                . 'LEFT JOIN tag AS t ON t.category_id = c.id GROUP BY c.name ORDER BY c.name'
            )->fetchAll(PDO::FETCH_KEY_PAIR) |> array_map(intval(...), ?),
        );

        self::loadImportedTagSeed();
        self::assertSame(6087, (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());
    }
}

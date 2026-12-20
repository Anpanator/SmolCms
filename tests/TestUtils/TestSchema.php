<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use RuntimeException;

use function file_get_contents;
use function is_string;
use function sprintf;

/**
 * Reads the test schema and the separate imported tag seed.
 *
 * `--init-db` loads `init_sqlite.sql` and then `import_tags.sql`. Functional
 * tests rebuild the schema for every test method; executing the 6,086 imported
 * tag inserts on every reset dominated the suite runtime. The fast schema keeps
 * the tables, indexes, and base seeds; tests that need the imported reference
 * tags opt in through FunctionalTestCase::loadImportedTagSeed().
 */
final class TestSchema
{
    private static ?string $schemaSql = null;
    private static ?string $importedTagSeedSql = null;

    private function __construct()
    {
    }

    /** Returns the consolidated schema and base seed script without imported tags. */
    public static function schemaSql(): string
    {
        return self::$schemaSql ??= self::readSql('init_sqlite.sql');
    }

    /** Returns the complete imported tag seed script. */
    public static function importedTagSeedSql(): string
    {
        return self::$importedTagSeedSql ??= self::readSql('import_tags.sql');
    }

    private static function readSql(string $filename): string
    {
        $path = ROOT_DIR . '/private/init/' . $filename;
        $sql = file_get_contents($path);
        if (!is_string($sql)) {
            throw new RuntimeException(sprintf('Could not read the SQL script: %s', $path));
        }

        return $sql;
    }
}

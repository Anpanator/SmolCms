<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use RuntimeException;

use function file_get_contents;
use function is_string;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * Splits the consolidated SQLite init script into the schema and the bulk
 * imported tag seed.
 *
 * `--init-db` loads the entire script. Functional tests rebuild the schema for
 * every test method, and executing the 6,087 imported tag inserts on every
 * reset dominated the suite runtime. The fast schema keeps the tables, indexes,
 * and base seeds; tests that need the imported reference tags opt in through
 * FunctionalTestCase::loadImportedTagSeed().
 */
final class TestSchema
{
    private const string BEGIN_MARKER = '-- BEGIN imported tag seed';
    private const string END_MARKER = '-- END imported tag seed';

    private static ?string $schemaSql = null;
    private static ?string $importedTagSeedSql = null;

    private function __construct()
    {
    }

    /** Returns the init script without the imported tag seed block. */
    public static function schemaSql(): string
    {
        if (self::$schemaSql === null) {
            [$schemaSql] = self::splitInitSql();
            self::$schemaSql = $schemaSql;
        }

        return self::$schemaSql;
    }

    /** Returns the imported tag seed statements without the surrounding markers. */
    public static function importedTagSeedSql(): string
    {
        if (self::$importedTagSeedSql === null) {
            [, $importedTagSeedSql] = self::splitInitSql();
            self::$importedTagSeedSql = $importedTagSeedSql;
        }

        return self::$importedTagSeedSql;
    }

    /** @return array{string, string} */
    private static function splitInitSql(): array
    {
        $path = ROOT_DIR . '/private/init/init_sqlite.sql';
        $sql = file_get_contents($path);
        if (!is_string($sql)) {
            throw new RuntimeException(sprintf('Could not read the SQLite init script: %s', $path));
        }

        $beginOffset = strpos($sql, self::BEGIN_MARKER);
        $endOffset = $beginOffset === false ? false : strpos($sql, self::END_MARKER, $beginOffset);
        if ($beginOffset === false || $endOffset === false) {
            throw new RuntimeException(sprintf(
                'The SQLite init script must contain exactly one "%s" ... "%s" block.',
                self::BEGIN_MARKER,
                self::END_MARKER,
            ));
        }
        if (strpos($sql, self::BEGIN_MARKER, $beginOffset + strlen(self::BEGIN_MARKER)) !== false
            || strpos($sql, self::END_MARKER, $endOffset + strlen(self::END_MARKER)) !== false) {
            throw new RuntimeException('The SQLite init script contains more than one imported tag seed block.');
        }

        $beginLineEnd = strpos($sql, "\n", $beginOffset);
        if ($beginLineEnd === false) {
            throw new RuntimeException('The imported tag seed block has no seed statements.');
        }

        $schemaSql = substr($sql, 0, $beginOffset)
            . substr($sql, $endOffset + strlen(self::END_MARKER));
        $importedTagSeedSql = substr($sql, $beginLineEnd + 1, $endOffset - $beginLineEnd - 1);

        return [$schemaSql, $importedTagSeedSql];
    }
}

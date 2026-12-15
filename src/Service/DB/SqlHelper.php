<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

use PDO;
use PDOException;
use Pdo\Sqlite;
use Throwable;

/**
 * Small SQL text and database-error helpers shared by entity services and the
 * schema executors. The application targets SQLite, so identifier quoting uses
 * double quotes and LIKE patterns use a backslash escape character.
 */
final class SqlHelper
{
    /**
     * SQLite connection-local function that applies Unicode full case folding.
     * SQLite's built-in LOWER() and LIKE only fold ASCII characters.
     */
    public const string SQLITE_CASE_FOLD_FUNCTION = 'smolcms_unicode_fold';

    private function __construct()
    {
    }

    /**
     * Escapes a value for use inside a LIKE pattern whose SQL declares
     * ESCAPE '\'. The input is matched literally after this transformation.
     */
    public static function escapeLikePattern(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Applies Unicode full case folding for case-insensitive text matching.
     */
    public static function foldCase(string $value): string
    {
        return mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');
    }

    /**
     * Builds a literal case-folded substring LIKE pattern.
     */
    public static function foldCaseLikePattern(string $value): string
    {
        return '%' . self::escapeLikePattern(self::foldCase($value)) . '%';
    }

    /**
     * Wraps an SQL expression with the registered Unicode case-folding function.
     */
    public static function foldCaseSql(string $expression): string
    {
        return self::SQLITE_CASE_FOLD_FUNCTION . '(' . $expression . ')';
    }

    /**
     * Registers connection-local SQLite functions required by queries on $pdo.
     */
    public static function registerSqliteFunctions(PDO $pdo): void
    {
        if (!$pdo instanceof Sqlite) {
            return;
        }
        $pdo->createFunction(
            self::SQLITE_CASE_FOLD_FUNCTION,
            static fn(mixed $value): ?string => $value === null
                ? null
                : self::foldCase((string)$value),
            1,
            Sqlite::DETERMINISTIC,
        );
    }

    /**
     * Quotes an SQL identifier, doubling embedded double quotes.
     */
    public static function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * Detects a unique-constraint failure by inspecting PDO error metadata while
     * walking the exception chain.
     *
     * MySQL duplicate-key (1062) and SQL Server unique-index (2601/2627) driver
     * codes and PostgreSQL SQLSTATE 23505 are unambiguous. SQLite reports every
     * constraint failure as SQLSTATE 23000 with driver code 19 and does not
     * expose its extended result code through PDO; uniqueness there is only
     * distinguishable by SQLite's stable error text "UNIQUE constraint failed"
     * or "PRIMARY KEY constraint failed". The driver code alone is never enough,
     * and SQLSTATE 23000 without a specific driver signal is not unique.
     */
    public static function isUniqueConstraintViolation(Throwable $throwable): bool
    {
        for ($current = $throwable; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof PDOException && self::isUniqueConstraintError($current)) {
                return true;
            }
        }
        return false;
    }

    private static function isUniqueConstraintError(PDOException $exception): bool
    {
        $errorInfo = $exception->errorInfo ?? null;
        $sqlState = null;
        $driverCode = null;
        if (is_array($errorInfo)) {
            $sqlState = isset($errorInfo[0]) && is_string($errorInfo[0]) ? $errorInfo[0] : null;
            $driverCode = isset($errorInfo[1]) && is_numeric($errorInfo[1]) ? (int)$errorInfo[1] : null;
        }

        $code = $exception->getCode();
        if ($sqlState === null && is_string($code) && $code !== '') {
            $sqlState = $code;
        }
        if ($driverCode === null && is_int($code) && $code !== 0) {
            $driverCode = $code;
        }

        if ($driverCode !== null && in_array($driverCode, [1062, 2601, 2627], true)) {
            return true;
        }
        if ($sqlState === '23505') {
            return true;
        }
        if ($driverCode === 19) {
            $message = $exception->getMessage();
            return str_contains($message, 'UNIQUE constraint failed')
                || str_contains($message, 'PRIMARY KEY constraint failed');
        }
        return false;
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

/**
 * Small SQL text helpers shared by entity services and the schema executors.
 * The application targets SQLite, so identifier quoting uses double quotes and
 * LIKE patterns use a backslash escape character.
 */
final class SqlHelper
{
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
     * Quotes an SQL identifier, doubling embedded double quotes.
     */
    public static function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}

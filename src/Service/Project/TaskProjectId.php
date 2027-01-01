<?php

declare(strict_types=1);

namespace SmolCms\Service\Project;

use SmolCms\Service\Validation\PositiveInteger;

/**
 * Canonical displayed Project ID shape `{taskShort}-{sequence}`. Task shorts
 * are 1-10 ASCII letters or digits starting with a letter, and sequences are
 * positive decimal integers without leading zeros that fit in a PHP integer.
 * Task-short matching is case-insensitive.
 */
final class TaskProjectId
{
    public const string PATTERN = '/^([A-Z][A-Z0-9]{0,9})-([1-9][0-9]*)$/Di';

    private function __construct()
    {
    }

    public static function isValid(string $value): bool
    {
        return self::tryParseSequence($value) !== null;
    }

    public static function tryParseSequence(string $value): ?int
    {
        if (preg_match(self::PATTERN, $value, $matches) !== 1) {
            return null;
        }

        return PositiveInteger::tryParse($matches[2]);
    }
}

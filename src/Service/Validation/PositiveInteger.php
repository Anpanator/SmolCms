<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation;

/**
 * Shared parser for positive and non-negative decimal integers supplied as JSON
 * numbers or decimal strings. Leading zeros are normalized, values beyond
 * PHP_INT_MAX are rejected, and surrounding whitespace is rejected unless the
 * caller requests trimming explicitly.
 */
final class PositiveInteger
{
    private function __construct()
    {
    }

    public static function tryParse(mixed $value, bool $trim = false): ?int
    {
        $parsed = self::tryParseNonNegative($value, $trim);

        return $parsed !== null && $parsed > 0 ? $parsed : null;
    }

    public static function tryParseNonNegative(mixed $value, bool $trim = false): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (!is_string($value)) {
            return null;
        }

        $digits = $trim ? trim($value) : $value;
        if ($digits === '' || !ctype_digit($digits)) {
            return null;
        }
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return 0;
        }
        $maximum = (string)PHP_INT_MAX;
        $lengthComparison = strlen($digits) <=> strlen($maximum);
        if ($lengthComparison > 0 || ($lengthComparison === 0 && strcmp($digits, $maximum) > 0)) {
            return null;
        }

        return (int)$digits;
    }
}

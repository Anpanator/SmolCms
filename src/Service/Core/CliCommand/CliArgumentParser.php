<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

/**
 * Shared parsing helpers for positional CLI arguments.
 */
final class CliArgumentParser
{
    private function __construct()
    {
    }

    /**
     * Parses the first argument as a positive integer, or returns $default when
     * no argument was supplied. Invalid values return null.
     *
     * @param list<mixed> $arguments
     */
    public static function optionalPositiveInteger(array $arguments, int $default): ?int
    {
        $raw = $arguments[0] ?? null;
        return $raw === null ? $default : self::positiveInteger($raw);
    }

    /**
     * Accepts only plain positive decimal integer literals that fit in a PHP int.
     */
    public static function positiveInteger(mixed $raw): ?int
    {
        if (!is_string($raw) || $raw === '' || !ctype_digit($raw)) {
            return null;
        }
        $digits = ltrim($raw, '0');
        if ($digits === '') {
            return null;
        }
        $maximum = (string)PHP_INT_MAX;
        if (strlen($digits) > strlen($maximum)
            || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            return null;
        }
        return (int)$digits;
    }

    /**
     * Formats the shared usage message for an invalid batch-size argument.
     */
    public static function batchSizeUsageMessage(string $flag, int $default): string
    {
        return "Usage: $flag [batch-size]\n"
            . "Batch size must be a positive integer; default is $default.\n";
    }
}

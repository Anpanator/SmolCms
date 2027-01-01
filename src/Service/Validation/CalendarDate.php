<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation;

use DateTimeImmutable;
use DateTimeZone;
use SmolCms\Data\Constant\DateTimeFormat;

/**
 * Strict parser for real calendar dates in YYYY-MM-DD form. Request validation
 * and domain services share this parser so date acceptance stays identical.
 */
final class CalendarDate
{
    public const string FORMAT = DateTimeFormat::DATE;
    public const string PATTERN = '/^\d{4}-\d{2}-\d{2}$/';

    private function __construct()
    {
    }

    public static function matchesFormat(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }

    public static function tryParse(string $value, ?DateTimeZone $timeZone = null): ?DateTimeImmutable
    {
        if (!self::matchesFormat($value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat(
            '!' . self::FORMAT,
            $value,
            $timeZone ?? new DateTimeZone('UTC'),
        );
        if ($date === false || $date->format(self::FORMAT) !== $value) {
            return null;
        }
        return $date;
    }

    public static function format(DateTimeImmutable $date): string
    {
        return $date->format(self::FORMAT);
    }
}

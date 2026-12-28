<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use DateTimeImmutable;
use DateTimeZone;
use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a real calendar date in YYYY-MM-DD format, rejecting malformed
 * strings and impossible dates such as 2026-02-30.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateCalendarDate implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        return $value === null || self::isValid($value);
    }

    public static function isValid(mixed $value): bool
    {
        if (!is_string($value) || preg_match(ExpenseCalculatorLimits::DATE_PATTERN, $value) !== 1) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat(
            '!' . ExpenseCalculatorLimits::DATE_FORMAT,
            $value,
            new DateTimeZone('UTC'),
        );
        return $date !== false && $date->format(ExpenseCalculatorLimits::DATE_FORMAT) === $value;
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a valid calendar date in YYYY-MM-DD format.';
    }
}

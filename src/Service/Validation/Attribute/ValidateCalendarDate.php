<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Validation\CalendarDate;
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
        return is_string($value) && CalendarDate::tryParse($value) !== null;
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a valid calendar date in YYYY-MM-DD format.';
    }
}

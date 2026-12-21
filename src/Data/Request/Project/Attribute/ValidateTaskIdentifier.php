<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a positive numeric task ID (integer or decimal string) or a canonical
 * displayed Project ID (`{taskShort}-{sequence}`). Project ID lookup remains
 * case-insensitive in the task service.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateTaskIdentifier implements PropertyValidationAttribute
{
    private const string PROJECT_ID_PATTERN = '/^([A-Z][A-Z0-9]{0,9})-([1-9][0-9]*)$/Di';

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (is_int($value)) {
            return $value > 0;
        }
        if (!is_string($value) || $value === '') {
            return false;
        }
        if (ctype_digit($value)) {
            return self::isPositiveSafeDecimal($value);
        }
        if (preg_match(self::PROJECT_ID_PATTERN, $value, $matches) !== 1) {
            return false;
        }

        return self::isPositiveSafeDecimal($matches[2]);
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a positive numeric task ID or canonical Project ID.';
    }

    private static function isPositiveSafeDecimal(string $digits): bool
    {
        $normalized = ltrim($digits, '0');
        if ($normalized === '') {
            return false;
        }
        $maximum = (string)PHP_INT_MAX;
        $lengthComparison = strlen($normalized) <=> strlen($maximum);

        return $lengthComparison < 0
            || ($lengthComparison === 0 && strcmp($normalized, $maximum) <= 0);
    }
}

<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a positive integer or a positive integer string. JSON bodies deliver
 * numbers, form bodies deliver strings, and both are valid request input.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidatePositiveId implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }
        if (!is_string($value) || $value === '' || !ctype_digit($value)) {
            return false;
        }

        $digits = ltrim($value, '0');
        if ($digits === '') {
            return false;
        }
        $maximum = (string)PHP_INT_MAX;
        $lengthComparison = strlen($digits) <=> strlen($maximum);

        return $lengthComparison < 0
            || ($lengthComparison === 0 && strcmp($digits, $maximum) <= 0);
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a positive integer ID.';
    }
}

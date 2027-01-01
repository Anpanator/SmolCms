<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a map of positive integer field IDs to scalar or null values.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateFieldValueMap implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        return self::isValidMap($value);
    }

    public static function isValidMap(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $rawFieldId => $rawValue) {
            if (PositiveInteger::tryParse($rawFieldId) === null) {
                return false;
            }
            if ($rawValue === null) {
                continue;
            }
            if (!is_scalar($rawValue)) {
                return false;
            }
            if (is_string($rawValue) && !mb_check_encoding($rawValue, 'UTF-8')) {
                return false;
            }
        }
        return true;
    }

    public function getErrorMessage(): string
    {
        return 'Field values must map positive integer field IDs to scalar or null values.';
    }
}

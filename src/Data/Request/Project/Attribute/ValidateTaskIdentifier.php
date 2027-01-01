<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Service\Project\TaskProjectId;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a positive numeric task ID (integer or decimal string) or a canonical
 * displayed Project ID (`{taskShort}-{sequence}`). Project ID lookup remains
 * case-insensitive in the task service.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateTaskIdentifier implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        return $value === null || self::isValid($value);
    }

    public static function isValid(mixed $value): bool
    {
        if (PositiveInteger::tryParse($value) !== null) {
            return true;
        }

        return is_string($value) && TaskProjectId::isValid($value);
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a positive numeric task ID or canonical Project ID.';
    }
}

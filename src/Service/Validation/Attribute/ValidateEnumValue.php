<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Validation\EnumValue;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a backing value of a case of the given enum instead of a hand-written
 * list of allowed values that would have to be kept in sync with the enum.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateEnumValue implements PropertyValidationAttribute
{
    /** @param class-string<\BackedEnum> $enumClass */
    public function __construct(private string $enumClass)
    {
    }

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        return EnumValue::tryParse($this->enumClass, $value) !== null;
    }

    public function getErrorMessage(): string
    {
        $values = EnumValue::values($this->enumClass);
        return 'Value must be one of: ' . implode(', ', $values);
    }
}

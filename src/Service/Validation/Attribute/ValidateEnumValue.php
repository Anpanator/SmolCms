<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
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
        // tryFrom() rejects a wrong scalar type with a TypeError, so compare the backing type first.
        $cases = ($this->enumClass)::cases();
        if ($cases === [] || gettype($value) !== gettype($cases[0]->value)) {
            return false;
        }
        return ($this->enumClass)::tryFrom($value) !== null;
    }

    public function getErrorMessage(): string
    {
        $values = ($this->enumClass)::cases()
            |> array_column(?, 'value');
        return 'Value must be one of: ' . implode(', ', $values);
    }
}

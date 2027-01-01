<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use ReflectionProperty;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires a value to differ from a sibling property. Positive integer IDs
 * compare after normalization, so 5 and "05" count as the same ID.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateDifferentFrom implements PropertyValidationAttribute
{
    public function __construct(private string $property)
    {
    }

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!property_exists($context->object, $this->property)) {
            return false;
        }
        $other = (new ReflectionProperty($context->object, $this->property))->getValue($context->object);
        if ($other === null) {
            return true;
        }
        $normalizedValue = PositiveInteger::tryParse($value);
        $normalizedOther = PositiveInteger::tryParse($other);
        if ($normalizedValue !== null && $normalizedOther !== null) {
            return $normalizedValue !== $normalizedOther;
        }
        return $value !== $other;
    }

    public function getErrorMessage(): string
    {
        return "Value must differ from {$this->property}.";
    }
}

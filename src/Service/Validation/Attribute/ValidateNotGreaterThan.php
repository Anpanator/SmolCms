<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use ReflectionProperty;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires an integer value or integer string to be less than or equal to a
 * sibling property. Missing or malformed values are left to their own rules.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateNotGreaterThan implements PropertyValidationAttribute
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
        $comparableValue = self::comparable($value);
        $comparableOther = self::comparable($other);
        if ($comparableValue === null || $comparableOther === null) {
            return true;
        }
        return $comparableValue <= $comparableOther;
    }

    public function getErrorMessage(): string
    {
        return "Value must not be greater than {$this->property}.";
    }

    private static function comparable(mixed $value): int|float|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if (!is_string($value)) {
            return null;
        }
        return PositiveInteger::tryParseNonNegative($value);
    }
}

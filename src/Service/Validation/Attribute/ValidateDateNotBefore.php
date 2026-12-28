<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use ReflectionProperty;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires a calendar date to be equal to or later than a sibling property.
 * Missing or malformed values are left to their own validation rules.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateDateNotBefore implements PropertyValidationAttribute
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
        if (!is_string($value) || !is_string($other)
            || !ValidateCalendarDate::isValid($value) || !ValidateCalendarDate::isValid($other)) {
            return true;
        }
        return strcmp($value, $other) >= 0;
    }

    public function getErrorMessage(): string
    {
        return "Value must not be earlier than {$this->property}.";
    }
}

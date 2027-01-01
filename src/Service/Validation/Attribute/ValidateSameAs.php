<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use ReflectionProperty;
use SensitiveParameter;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a value identical to another property of the validated object, for
 * confirmations such as a repeated password. The sibling is read from the
 * ValidationContext, which carries the object being validated.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateSameAs implements PropertyValidationAttribute
{
    public function __construct(private string $property)
    {
    }

    public function validate(#[SensitiveParameter] mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!property_exists($context->object, $this->property)) {
            return false;
        }
        $other = (new ReflectionProperty($context->object, $this->property))->getValue($context->object);
        return $other === $value;
    }

    public function getErrorMessage(): string
    {
        return "Value must be identical to {$this->property}.";
    }
}

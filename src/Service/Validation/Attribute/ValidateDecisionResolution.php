<?php
declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires exactly one of `optionId` and `customText` for decision resolution.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateDecisionResolution implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        $customText = property_exists($context->object, 'customText')
            ? $context->object->customText
            : null;
        return ($value !== null) xor ($customText !== null);
    }

    public function getErrorMessage(): string
    {
        return 'Provide exactly one of optionId or customText.';
    }
}

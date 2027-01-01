<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a list of positive numeric task IDs or canonical Project IDs.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateTaskIdentifierList implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!ValidateTaskIdentifier::isValid($item)) {
                return false;
            }
        }
        return true;
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a list of positive numeric task IDs or canonical Project IDs.';
    }
}

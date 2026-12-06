<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts the boolean representations JSON and form bodies can produce.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateBooleanFlag implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }

        return is_bool($value)
            || in_array($value, [0, 1, '0', '1', 'true', 'false'], true);
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a boolean.';
    }
}

<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a positive integer or a positive integer string. JSON bodies deliver
 * numbers, form bodies deliver strings, and both are valid request input.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidatePositiveId implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        return PositiveInteger::tryParse($value) !== null;
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a positive integer ID.';
    }
}

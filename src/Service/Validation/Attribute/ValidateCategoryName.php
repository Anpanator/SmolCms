<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Tag\TagName;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a name that TagService will store as a tag category: like ValidateTagName,
 * but category names keep their case, so no case folding is applied.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateCategoryName implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        return $value === null || (is_string($value) && TagName::isValidCategory($value));
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a category name of 1–100 characters without commas.';
    }
}

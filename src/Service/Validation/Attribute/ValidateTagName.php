<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Tag\TagName;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a name that TagService will store as a tag: 1–100 characters after
 * whitespace normalization and case folding, without commas. Null is allowed
 * unless a ValidateNotNull attribute rejects it.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateTagName implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        return $value === null || (is_string($value) && TagName::isValid($value));
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a tag name of 1–100 characters without commas.';
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Tag\TagName;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a name that the tag services will store: 1–100 characters after
 * whitespace normalization and case folding, without commas. Null is allowed
 * unless a ValidateNotNull attribute rejects it.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateTagName implements PropertyValidationAttribute
{
    public function __construct(private bool $allowReserved = false)
    {
    }

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_string($value)) {
            return false;
        }
        return $this->allowReserved ? TagName::isValid($value) : TagName::isValidWritable($value);
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a tag name of 1–100 characters without commas.';
    }
}

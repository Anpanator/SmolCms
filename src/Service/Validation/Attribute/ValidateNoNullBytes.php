<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY)]
readonly class ValidateNoNullBytes implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        return is_string($value) && !str_contains($value, "\0");
    }

    public function getErrorMessage(): string
    {
        return 'Value must not contain NUL bytes.';
    }
}

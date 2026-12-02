<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY)]
readonly class ValidateNotNull implements PropertyValidationAttribute
{
    /**
     * @inheritDoc
     */
    public function validate(mixed $value, ValidationContext $context): bool
    {
        return $value !== null;
    }

    public function getErrorMessage(): string
    {
        return 'Value cannot be null';
    }
}

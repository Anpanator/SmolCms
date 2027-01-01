<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\Service\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateIntegerString implements PropertyValidationAttribute
{
    public function __construct(
        private int $min,
        private int $max,
    ) {
    }

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_string($value)) {
            return false;
        }
        $parsed = PositiveInteger::tryParseNonNegative($value);

        return $parsed !== null && $parsed >= $this->min && $parsed <= $this->max;
    }

    public function getErrorMessage(): string
    {
        return "Value must be an integer string between {$this->min} and {$this->max}.";
    }
}

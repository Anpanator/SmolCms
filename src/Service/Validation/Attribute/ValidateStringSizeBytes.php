<?php
declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY)]
readonly class ValidateStringSizeBytes implements PropertyValidationAttribute
{

    public function __construct(private int $max)
    {
    }

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        return is_string($value) && strlen($value) <= $this->max;
    }

    public function max(): int
    {
        return $this->max;
    }

    public function getErrorMessage(): string
    {
        return 'Value size must be at most ' . $this->max . ' bytes';
    }
}

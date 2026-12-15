<?php
declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY)]
readonly class ValidateStringSize implements PropertyValidationAttribute
{

    public function __construct(
        private int  $minLength = 0,
        private ?int $maxLength = null,
        /** Measure the value without leading and trailing whitespace, as the browser does. */
        private bool $trim = false,
    ) {
    }

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return false;
        }
        $length = ($this->trim ? mb_trim($value) : $value)
            |> mb_strlen(?, 'UTF-8');
        if ($length < $this->minLength) {
            return false;
        }
        if ($this->maxLength !== null && $length > $this->maxLength) {
            return false;
        }
        return true;
    }

    public function minLength(): int
    {
        return $this->minLength;
    }

    public function maxLength(): ?int
    {
        return $this->maxLength;
    }

    public function trim(): bool
    {
        return $this->trim;
    }

    public function getErrorMessage(): string
    {
        $message = "String value must have at least {$this->minLength} characters";
        if ($this->maxLength !== null) {
            $message .= " and no more than {$this->maxLength} characters";
        }
        return $message;
    }
}

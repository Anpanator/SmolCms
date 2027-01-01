<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\Service\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidatePage implements PropertyValidationAttribute
{
    public function __construct(private int $itemsPerPage)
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
        $page = PositiveInteger::tryParse($value);
        if ($page === null) {
            return false;
        }

        return $page - 1 <= intdiv(PHP_INT_MAX, $this->itemsPerPage);
    }

    public function getErrorMessage(): string
    {
        return "Page must be a positive integer small enough for {$this->itemsPerPage} items per page.";
    }
}

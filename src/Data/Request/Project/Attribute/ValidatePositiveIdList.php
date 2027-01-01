<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a list of positive integer IDs or positive integer strings.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidatePositiveIdList implements PropertyValidationAttribute
{
    public function __construct(private bool $allowEmpty = true)
    {
    }

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        if (!$this->allowEmpty && $value === []) {
            return false;
        }
        foreach ($value as $item) {
            if (PositiveInteger::tryParse($item) === null) {
                return false;
            }
        }
        return true;
    }

    public function getErrorMessage(): string
    {
        return $this->allowEmpty
            ? 'Value must be a list of positive integer IDs.'
            : 'Value must be a non-empty list of positive integer IDs.';
    }
}

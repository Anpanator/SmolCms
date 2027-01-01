<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Service\Project\ProjectFieldValueRules;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Dynamic select fields need a non-empty list of unique, non-empty string
 * options. Other field types may omit options, and options sent for them are
 * ignored by the domain service.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateProjectFieldOptions implements PropertyValidationAttribute
{
    public function __construct(
        private bool $requiredForSelect = true,
    )
    {
    }

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return !$this->requiredForSelect || !$this->isSelectType($context);
        }
        if (!is_array($value)) {
            return false;
        }

        $seen = [];
        foreach ($value as $option) {
            if (!is_string($option) || !mb_check_encoding($option, 'UTF-8')) {
                return false;
            }
            $trimmed = mb_trim($option);
            if ($trimmed === ''
                || mb_strlen($trimmed) > ProjectFieldValueRules::FIELD_OPTION_MAX_LENGTH
                || isset($seen[$trimmed])
            ) {
                return false;
            }
            $seen[$trimmed] = true;
        }

        if ($this->isSelectType($context) && $value === []) {
            return false;
        }

        return true;
    }

    public function getErrorMessage(): string
    {
        return 'Select fields need a non-empty list of unique string options.';
    }

    private function isSelectType(ValidationContext $context): bool
    {
        return ($context->object->fieldType ?? null) === ProjectFieldType::SELECT->value;
    }
}

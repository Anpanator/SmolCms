<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires non-empty task-search field filters to map positive integer field
 * IDs to scalar or null values and to name a valid projectId. Field-definition
 * checks stay in TaskService::search() after the visibility check.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateSearchFieldFilters implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if (!ValidateFieldValueMap::isValidMap($value)) {
            return false;
        }
        if (!is_array($value) || $value === []) {
            return true;
        }
        $object = $context->object;
        if (!property_exists($object, 'projectId')) {
            return false;
        }
        return PositiveInteger::tryParse($object->projectId) !== null;
    }

    public function getErrorMessage(): string
    {
        return 'Field filters require a projectId and a valid map of field IDs to values.';
    }
}

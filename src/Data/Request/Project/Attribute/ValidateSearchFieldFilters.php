<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Exception\BadRequestException;
use SmolCms\Service\Project\ProjectTaskFieldFilterService;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires non-empty task-search field filters to name a projectId and pass
 * the shared project field filter rules for that project's field definitions.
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
        $projectId = PositiveInteger::tryParse($object->projectId);
        if ($projectId === null) {
            return false;
        }
        $filterService = $context->service(ProjectTaskFieldFilterService::class);
        try {
            $filterService->normalize($projectId, $value);
            return true;
        } catch (BadRequestException) {
            return false;
        }
    }

    public function getErrorMessage(): string
    {
        return 'Field filters require a projectId and a valid map of field IDs to values.';
    }
}

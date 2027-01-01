<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project\Attribute;

use Attribute;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a map of task project IDs to positive state IDs or null and rejects
 * entries for projects outside the sibling projectIds list.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateInitialStates implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_array($value)) {
            return false;
        }
        if ($value === []) {
            return true;
        }
        $object = $context->object;
        if (!property_exists($object, 'projectIds')) {
            return false;
        }
        $projectIds = $object->projectIds;
        if (!is_array($projectIds)) {
            return false;
        }
        $allowedProjects = [];
        foreach ($projectIds as $projectId) {
            $parsedProjectId = PositiveInteger::tryParse($projectId);
            if ($parsedProjectId !== null) {
                $allowedProjects[$parsedProjectId] = true;
            }
        }
        foreach ($value as $rawProjectId => $rawStateId) {
            $projectId = PositiveInteger::tryParse($rawProjectId);
            if ($projectId === null || !isset($allowedProjects[$projectId])) {
                return false;
            }
            if ($rawStateId !== null && PositiveInteger::tryParse($rawStateId) === null) {
                return false;
            }
        }
        return true;
    }

    public function getErrorMessage(): string
    {
        return 'Initial states must map task project IDs to positive state IDs or null.';
    }
}

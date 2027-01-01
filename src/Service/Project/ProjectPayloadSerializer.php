<?php

declare(strict_types=1);

namespace SmolCms\Service\Project;

use SmolCms\Data\Persistence\ProjectStateEntity;
use SmolCms\Data\Persistence\ProjectTaskFieldEntity;
use SmolCms\Exception\InvalidStateException;

/**
 * Serializes project field and state definitions for project and task
 * responses, keeping the shared payload shapes identical across endpoints.
 */
final class ProjectPayloadSerializer
{
    private function __construct()
    {
    }

    /**
     * @return array{id: int, name: string, fieldType: string, options: list<string>, required: bool, position: int}
     */
    public static function field(ProjectTaskFieldEntity $field): array
    {
        return [
            'id' => $field->getId() ?? throw new InvalidStateException('Field ID must be set.'),
            'name' => $field->getName(),
            'fieldType' => $field->getFieldType()->value,
            'options' => ProjectFieldValueRules::decodeOptions($field->getOptions()),
            'required' => $field->getRequired() === 1,
            'position' => $field->getPosition(),
        ];
    }

    /**
     * @return array{
     *     id: int,
     *     projectId: int,
     *     name: string,
     *     fieldType: string,
     *     options: list<string>,
     *     required: bool,
     *     position: int
     * }
     */
    public static function availableField(ProjectTaskFieldEntity $field): array
    {
        return [
            'id' => $field->getId() ?? throw new InvalidStateException('Field ID must be set.'),
            'projectId' => $field->getProjectId(),
            'name' => $field->getName(),
            'fieldType' => $field->getFieldType()->value,
            'options' => ProjectFieldValueRules::decodeOptions($field->getOptions()),
            'required' => $field->getRequired() === 1,
            'position' => $field->getPosition(),
        ];
    }

    /**
     * @return array{id: int, name: string, kind: string, position: int}
     */
    public static function state(ProjectStateEntity $state): array
    {
        return [
            'id' => $state->getId() ?? throw new InvalidStateException('State ID must be set.'),
            'name' => $state->getName(),
            'kind' => $state->getKind()->value,
            'position' => $state->getPosition(),
        ];
    }
}

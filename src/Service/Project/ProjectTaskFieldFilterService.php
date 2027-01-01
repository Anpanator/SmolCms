<?php

declare(strict_types=1);

namespace SmolCms\Service\Project;

use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Persistence\ProjectTaskFieldEntity;
use SmolCms\Exception\BadRequestException;
use SmolCms\Exception\ProjectTaskValidationException;
use SmolCms\Service\DB\ProjectTaskFieldEntityService;
use SmolCms\Service\Validation\PositiveInteger;

/**
 * Normalizes custom-field filter values against one project's field
 * definitions through the shared value rules. Both the board and task search
 * use the same semantics: text matches partially and Unicode-aware
 * case-insensitively, numbers compare numerically, and date, select, and
 * checkbox values match exactly. Empty or whitespace-only filters are ignored.
 */
readonly class ProjectTaskFieldFilterService
{
    public function __construct(
        private ProjectTaskFieldEntityService $projectTaskFieldEntityService,
    )
    {
    }

    /**
     * @param array<int|string, mixed>|null $fieldValues
     * @return list<array{fieldId: int, fieldType: string, value: string}>
     */
    public function normalize(int $projectId, ?array $fieldValues): array
    {
        if ($fieldValues === null || $fieldValues === []) {
            return [];
        }

        $fields = [];
        foreach ($this->projectTaskFieldEntityService->findForProject($projectId) as $field) {
            $fieldId = $field->getId();
            if ($fieldId !== null) {
                $fields[$fieldId] = $field;
            }
        }

        $filters = [];
        foreach ($fieldValues as $rawFieldId => $rawValue) {
            $fieldId = self::normalizeFieldId($rawFieldId);
            $field = $fields[$fieldId]
                ?? throw new BadRequestException('A field filter does not belong to this project.');
            $value = self::normalizeValue($field, $rawValue);
            if ($value === null) {
                continue;
            }
            $filters[] = [
                'fieldId' => $fieldId,
                'fieldType' => $field->getFieldType()->value,
                'value' => $value,
            ];
        }

        return $filters;
    }

    private static function normalizeFieldId(int|string $value): int
    {
        return PositiveInteger::tryParse($value)
            ?? throw new BadRequestException('Field filters must use positive integer field IDs.');
    }

    private static function normalizeValue(ProjectTaskFieldEntity $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $fieldType = $field->getFieldType();
        if ($fieldType !== ProjectFieldType::CHECKBOX
            && is_string($value)
            && mb_check_encoding($value, 'UTF-8')
            && mb_trim($value) === ''
        ) {
            return null;
        }
        try {
            return ProjectFieldValueRules::normalize(
                $fieldType,
                $value,
                ProjectFieldValueRules::decodeOptions($field->getOptions()),
            );
        } catch (ProjectTaskValidationException $exception) {
            throw new BadRequestException($exception->getMessage());
        }
    }
}

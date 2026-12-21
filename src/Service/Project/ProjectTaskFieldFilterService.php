<?php

declare(strict_types=1);

namespace SmolCms\Service\Project;

use DateTimeImmutable;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Persistence\ProjectTaskFieldEntity;
use SmolCms\Exception\BadRequestException;
use SmolCms\Service\DB\ProjectTaskFieldEntityService;

/**
 * Normalizes custom-field filter values against one project's field
 * definitions. Both the board and task search use the same semantics: text
 * matches partially and Unicode-aware case-insensitively, numbers compare
 * numerically, and date, select, and checkbox values match exactly.
 */
readonly class ProjectTaskFieldFilterService
{
    public const int VALUE_MAX_LENGTH = 1000;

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
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value !== '' && ctype_digit($value) && (int)$value > 0) {
                return (int)$value;
            }
        }

        throw new BadRequestException('Field filters must use positive integer field IDs.');
    }

    private static function normalizeValue(ProjectTaskFieldEntity $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($field->getFieldType()) {
            ProjectFieldType::TEXT => self::normalizeText($value),
            ProjectFieldType::NUMBER => self::normalizeNumber($value),
            ProjectFieldType::DATE => self::normalizeDate($value),
            ProjectFieldType::SELECT => self::normalizeSelect($field, $value),
            ProjectFieldType::CHECKBOX => self::normalizeCheckbox($value),
        };
    }

    private static function normalizeText(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            throw new BadRequestException('Text field filters must be text.');
        }
        $normalized = (string)$value;
        if (!mb_check_encoding($normalized, 'UTF-8')) {
            throw new BadRequestException('Text field filters must be valid UTF-8.');
        }
        $normalized = mb_trim($normalized);
        if ($normalized === '') {
            return null;
        }
        if (mb_strlen($normalized) > self::VALUE_MAX_LENGTH) {
            throw new BadRequestException(
                'Text field filters must contain at most ' . self::VALUE_MAX_LENGTH . ' characters.'
            );
        }

        return $normalized;
    }

    private static function normalizeNumber(mixed $value): ?string
    {
        if (is_bool($value) || (!is_string($value) && !is_int($value) && !is_float($value))) {
            throw new BadRequestException('Number field filters must be numeric.');
        }
        $normalized = trim((string)$value);
        if ($normalized === '') {
            return null;
        }
        if (!is_numeric($normalized)) {
            throw new BadRequestException('Number field filters must be numeric.');
        }

        return $normalized;
    }

    private static function normalizeDate(mixed $value): ?string
    {
        if (!is_string($value)) {
            throw new BadRequestException('Date field filters must use Y-m-d.');
        }
        $normalized = trim($value);
        if ($normalized === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $normalized);
        if ($date === false || $date->format('Y-m-d') !== $normalized) {
            throw new BadRequestException('Date field filters must use Y-m-d.');
        }

        return $normalized;
    }

    private static function normalizeSelect(ProjectTaskFieldEntity $field, mixed $value): ?string
    {
        if (is_bool($value) || (!is_string($value) && !is_int($value) && !is_float($value))) {
            throw new BadRequestException('Select field filters must use one of the field options.');
        }
        $normalized = (string)$value;
        if (!mb_check_encoding($normalized, 'UTF-8')) {
            throw new BadRequestException('Select field filters must use valid UTF-8.');
        }
        $normalized = mb_trim($normalized);
        if ($normalized === '') {
            return null;
        }
        if (!in_array($normalized, self::decodeOptions($field->getOptions()), true)) {
            throw new BadRequestException('Select field filters must use one of the field options.');
        }

        return $normalized;
    }

    private static function normalizeCheckbox(mixed $value): ?string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($value === 1 || $value === '1' || $value === 'true') {
            return '1';
        }
        if ($value === 0 || $value === '0' || $value === 'false') {
            return '0';
        }

        throw new BadRequestException('Checkbox field filters must be checked or unchecked.');
    }

    /** @return list<string> */
    private static function decodeOptions(?string $options): array
    {
        if ($options === null || trim($options) === '') {
            return [];
        }
        $decoded = json_decode($options, true);

        return is_array($decoded)
            ? $decoded
                |> array_filter(?, is_string(...))
                |> array_values(...)
            : [];
    }
}

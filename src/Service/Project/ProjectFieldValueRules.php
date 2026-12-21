<?php
declare(strict_types=1);

namespace SmolCms\Service\Project;

use DateTimeImmutable;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Exception\ProjectTaskValidationException;

/**
 * Shared normalization rules for dynamic project field values. Task saves and
 * field-definition changes use the same rules, so stored values stay compatible
 * with the field they belong to.
 */
final class ProjectFieldValueRules
{
    public const int TEXT_MAX_LENGTH = 1000;

    private function __construct()
    {
    }

    /**
     * @param list<string> $options
     * @throws ProjectTaskValidationException
     */
    public static function normalize(ProjectFieldType $fieldType, mixed $value, array $options): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($fieldType) {
            ProjectFieldType::TEXT => self::normalizeText($value),
            ProjectFieldType::NUMBER => self::normalizeNumber($value),
            ProjectFieldType::DATE => self::normalizeDate($value),
            ProjectFieldType::SELECT => self::normalizeSelect($value, $options),
            ProjectFieldType::CHECKBOX => self::normalizeCheckbox($value),
        };
    }

    /**
     * Whether an already stored value is valid for a field definition. Missing
     * values are always compatible; stored values are normalized strings.
     *
     * @param list<string> $options
     */
    public static function isValidStoredValue(
        ProjectFieldType $fieldType,
        ?string $value,
        array $options,
    ): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        try {
            self::normalize($fieldType, $value, $options);
            return true;
        } catch (ProjectTaskValidationException) {
            return false;
        }
    }

    private static function normalizeText(mixed $value): string
    {
        if (is_bool($value) || (!is_string($value) && !is_int($value) && !is_float($value))) {
            throw new ProjectTaskValidationException('Text field value must be text.');
        }
        $normalized = is_string($value) ? $value : (string)$value;
        if (!mb_check_encoding($normalized, 'UTF-8')) {
            throw new ProjectTaskValidationException('Text field value must be valid UTF-8.');
        }
        if (mb_strlen($normalized) > self::TEXT_MAX_LENGTH) {
            throw new ProjectTaskValidationException('Text field value is too long.');
        }
        return $normalized;
    }

    private static function normalizeNumber(mixed $value): string
    {
        if (is_bool($value) || (!is_string($value) && !is_int($value) && !is_float($value))) {
            throw new ProjectTaskValidationException('Number field value must be numeric.');
        }
        $normalized = is_string($value) ? trim($value) : (string)$value;
        if ($normalized === '' || !is_numeric($normalized)) {
            throw new ProjectTaskValidationException('Number field value must be numeric.');
        }
        return $normalized;
    }

    private static function normalizeDate(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ProjectTaskValidationException('Date field value must use Y-m-d.');
        }
        $normalized = trim($value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $normalized);
        if ($date === false || $date->format('Y-m-d') !== $normalized) {
            throw new ProjectTaskValidationException('Date field value must use Y-m-d.');
        }
        return $normalized;
    }

    /** @param list<string> $options */
    private static function normalizeSelect(mixed $value, array $options): string
    {
        if (is_bool($value) || (!is_string($value) && !is_int($value) && !is_float($value))) {
            throw new ProjectTaskValidationException('Select field value must be one of the options.');
        }
        $normalized = (string)$value;
        if (!in_array($normalized, $options, true)) {
            throw new ProjectTaskValidationException('Select field value must be one of the options.');
        }
        return $normalized;
    }

    private static function normalizeCheckbox(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($value === 1 || $value === '1') {
            return '1';
        }
        if ($value === 0 || $value === '0') {
            return '0';
        }
        throw new ProjectTaskValidationException('Checkbox field value must be 0 or 1.');
    }
}

<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use InvalidArgumentException;
use SmolCms\Data\Constant\TaskCommentDecisionLimits;
use SmolCms\Data\Constant\TaskCommentDecisionType;

/**
 * Normalizes and validates the nested decision payload accepted by comment
 * creation. The same parser feeds the request attribute and the service, so
 * direct service calls cannot bypass the API rules.
 */
final readonly class TaskDecisionPayload
{
    /**
     * @return array{
     *     type: TaskCommentDecisionType,
     *     options: list<array{label: string, text: string}>
     * }|null
     * @throws InvalidArgumentException
     */
    public static function parse(mixed $payload): ?array
    {
        if ($payload === null) {
            return null;
        }
        if (!is_array($payload) || array_is_list($payload)) {
            throw new InvalidArgumentException('Decision must be an object.');
        }

        $typeValue = $payload['type'] ?? null;
        if (!is_string($typeValue)) {
            throw new InvalidArgumentException('Decision type is required.');
        }
        $type = TaskCommentDecisionType::tryFrom($typeValue);
        if ($type === null) {
            throw new InvalidArgumentException('Decision type must be simple or options.');
        }

        $rawOptions = $payload['options'] ?? [];
        if (!is_array($rawOptions) || !array_is_list($rawOptions)) {
            throw new InvalidArgumentException('Decision options must be a list.');
        }
        if ($type === TaskCommentDecisionType::SIMPLE) {
            if ($rawOptions !== []) {
                throw new InvalidArgumentException('Simple decisions do not accept options.');
            }
            return ['type' => $type, 'options' => []];
        }

        if ($rawOptions === []) {
            throw new InvalidArgumentException('Options decisions require at least one option.');
        }
        if (count($rawOptions) > TaskCommentDecisionLimits::MAX_OPTIONS) {
            throw new InvalidArgumentException(
                'A decision accepts at most ' . TaskCommentDecisionLimits::MAX_OPTIONS . ' options.'
            );
        }

        $options = [];
        $seenLabels = [];
        foreach ($rawOptions as $rawOption) {
            if (!is_array($rawOption) || array_is_list($rawOption)) {
                throw new InvalidArgumentException('Each decision option must be an object.');
            }
            $label = self::normalizeText($rawOption['label'] ?? null, TaskCommentDecisionLimits::MAX_LABEL_LENGTH);
            $text = self::normalizeText($rawOption['text'] ?? null, TaskCommentDecisionLimits::MAX_TEXT_LENGTH);
            $labelKey = mb_convert_case($label, MB_CASE_FOLD, 'UTF-8');
            if (array_key_exists($labelKey, $seenLabels)) {
                throw new InvalidArgumentException('Decision option labels must be unique.');
            }
            $seenLabels[$labelKey] = true;
            $options[] = ['label' => $label, 'text' => $text];
        }

        return ['type' => $type, 'options' => $options];
    }

    private static function normalizeText(mixed $value, int $maxLength): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Decision option labels and texts must be valid UTF-8 text.');
        }
        $value = mb_trim($value);
        $length = mb_strlen($value);
        if ($length < 1 || $length > $maxLength) {
            throw new InvalidArgumentException(
                'Decision option labels and texts must be between 1 and ' . $maxLength . ' characters.'
            );
        }
        return $value;
    }
}

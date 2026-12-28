<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires recurrence fields to match the selected interval: the fields that
 * interval needs must be present and all other recurrence fields must be null.
 * Invalid or missing intervals are left to ValidateNotNull/ValidateEnumValue.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateRecurrenceFields implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        $object = $context->object;
        foreach (['interval', 'dayOfWeek', 'dayOfMonth', 'month'] as $property) {
            if (!property_exists($object, $property)) {
                return false;
            }
        }
        $interval = self::intervalValue($object->interval);
        if ($interval === null) {
            return true;
        }

        $dayOfWeek = $object->dayOfWeek;
        $dayOfMonth = $object->dayOfMonth;
        $month = $object->month;
        return match ($interval) {
            ExpenseRecurrenceInterval::ONCE->value =>
                $dayOfWeek === null && $dayOfMonth === null && $month === null,
            ExpenseRecurrenceInterval::WEEKLY->value =>
                $dayOfWeek !== null && $dayOfMonth === null && $month === null,
            ExpenseRecurrenceInterval::MONTHLY->value =>
                $dayOfWeek === null && $dayOfMonth !== null && $month === null,
            ExpenseRecurrenceInterval::ANNUALLY->value =>
                $dayOfWeek === null && $dayOfMonth !== null && $month !== null,
            default => true,
        };
    }

    public static function intervalValue(mixed $interval): ?string
    {
        if ($interval instanceof ExpenseRecurrenceInterval) {
            return $interval->value;
        }
        return is_string($interval) ? $interval : null;
    }

    public function getErrorMessage(): string
    {
        return 'Recurrence fields do not match the selected interval.';
    }
}

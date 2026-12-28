<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Service\ExpenseCalculator\ExpenseRecurrenceService;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires an annual transaction day to exist in its month. Leap years are
 * allowed so February 29 is accepted; February 30 and April 31 are not.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateAnnualDay implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        $object = $context->object;
        foreach (['interval', 'dayOfMonth', 'month'] as $property) {
            if (!property_exists($object, $property)) {
                return false;
            }
        }
        if (ValidateRecurrenceFields::intervalValue($object->interval) !== ExpenseRecurrenceInterval::ANNUALLY->value) {
            return true;
        }

        $day = $object->dayOfMonth;
        $month = $object->month;
        if (!is_int($day) || !is_int($month)) {
            return true;
        }
        if ($month < 1 || $month > 12) {
            return true;
        }
        if ($day < 1) {
            return false;
        }
        return $day <= ExpenseRecurrenceService::daysInMonth(2024, $month);
    }

    public function getErrorMessage(): string
    {
        return 'Day must be a valid day for the selected month.';
    }
}

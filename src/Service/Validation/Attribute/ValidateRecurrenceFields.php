<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\ExpenseCalculator\ExpenseCalculatorRules;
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
        $interval = ExpenseCalculatorRules::tryParseInterval($object->interval);
        if ($interval === null) {
            return true;
        }

        return ExpenseCalculatorRules::recurrenceFieldsMatch(
            $interval,
            $object->dayOfWeek,
            $object->dayOfMonth,
            $object->month,
        );
    }

    public function getErrorMessage(): string
    {
        return 'Recurrence fields do not match the selected interval.';
    }
}

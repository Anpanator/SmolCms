<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Service\ExpenseCalculator\ExpenseCalculatorRules;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires a one-time transaction to use the default frequency of 1. A null
 * frequency is valid because the service defaults it to 1.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateOnceFrequency implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        $object = $context->object;
        if (!property_exists($object, 'interval') || !property_exists($object, 'frequency')) {
            return false;
        }
        if (ExpenseCalculatorRules::tryParseInterval($object->interval) !== ExpenseRecurrenceInterval::ONCE) {
            return true;
        }
        return ExpenseCalculatorRules::onceFrequencyMatches($object->frequency);
    }

    public function getErrorMessage(): string
    {
        return 'A one-time transaction must use frequency 1.';
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\ExpenseCalculator\ExpenseCalculatorRules;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires the period parameters that match the selected summary view and
 * rejects period parameters that do not apply to it.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateSummaryPeriod implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        $object = $context->object;
        foreach (['view', 'month', 'week'] as $property) {
            if (!property_exists($object, $property)) {
                return false;
            }
        }
        $view = ExpenseCalculatorRules::tryParseSummaryView($object->view);
        if ($view === null) {
            return true;
        }
        return ExpenseCalculatorRules::summaryPeriodMatches($view, $object->month, $object->week);
    }

    public function getErrorMessage(): string
    {
        return 'Summary period parameters must match the selected view.';
    }
}

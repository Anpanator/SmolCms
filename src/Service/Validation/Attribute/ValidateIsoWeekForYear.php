<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use ReflectionProperty;
use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Service\ExpenseCalculator\ExpenseCalculatorRules;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires an ISO week number to exist in the sibling ISO year, rejecting
 * week 53 in years that only have 52 ISO weeks.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateIsoWeekForYear implements PropertyValidationAttribute
{
    public function __construct(private string $yearProperty = 'year')
    {
    }

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!property_exists($context->object, $this->yearProperty)) {
            return false;
        }
        $year = (new ReflectionProperty($context->object, $this->yearProperty))
            ->getValue($context->object);
        $weekNumber = ExpenseCalculatorRules::tryParseIntegerValue($value);
        $isoYear = ExpenseCalculatorRules::tryParseIntegerValue($year);
        if ($weekNumber === null || $isoYear === null) {
            return true;
        }
        if (!ExpenseCalculatorRules::isValidYear($isoYear)
            || $weekNumber < ExpenseCalculatorLimits::MIN_WEEK
            || $weekNumber > ExpenseCalculatorLimits::MAX_WEEK) {
            return true;
        }
        return ExpenseCalculatorRules::isoWeekExistsInYear($isoYear, $weekNumber);
    }

    public function getErrorMessage(): string
    {
        return 'ISO week must exist in the selected ISO year.';
    }
}

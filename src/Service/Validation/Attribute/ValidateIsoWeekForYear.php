<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use ReflectionProperty;
use SmolCms\Service\ExpenseCalculator\ExpenseRecurrenceService;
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
        $weekNumber = self::toInt($value);
        $isoYear = self::toInt($year);
        if ($weekNumber === null || $isoYear === null) {
            return true;
        }
        if ($weekNumber < 1 || $weekNumber > 53 || $isoYear < 1 || $isoYear > 9999) {
            return true;
        }
        return $weekNumber <= ExpenseRecurrenceService::isoWeeksInYear($isoYear);
    }

    private static function toInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '' || !ctype_digit($value)) {
            return null;
        }
        $digits = ltrim($value, '0');
        if ($digits === '') {
            return 0;
        }
        $maximum = (string)PHP_INT_MAX;
        $comparison = strlen($digits) <=> strlen($maximum);
        if ($comparison > 0 || ($comparison === 0 && strcmp($digits, $maximum) > 0)) {
            return null;
        }
        return (int)$digits;
    }

    public function getErrorMessage(): string
    {
        return 'ISO week must exist in the selected ISO year.';
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Data\Constant\ExpenseSummaryView;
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
        $view = self::viewValue($object->view);
        if ($view === null) {
            return true;
        }
        $month = $object->month;
        $week = $object->week;
        return match ($view) {
            ExpenseSummaryView::MONTHLY->value => $month !== null && $week === null,
            ExpenseSummaryView::WEEKLY->value => $week !== null && $month === null,
            ExpenseSummaryView::ANNUAL->value => $month === null && $week === null,
            default => true,
        };
    }

    public static function viewValue(mixed $view): ?string
    {
        if ($view instanceof ExpenseSummaryView) {
            return $view->value;
        }
        return is_string($view) ? $view : null;
    }

    public function getErrorMessage(): string
    {
        return 'Summary period parameters must match the selected view.';
    }
}

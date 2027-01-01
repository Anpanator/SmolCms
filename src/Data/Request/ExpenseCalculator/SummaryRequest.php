<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\ExpenseCalculator;

use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\ExpenseSummaryView;
use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;
use SmolCms\Service\Validation\Attribute\ValidateIntegerString;
use SmolCms\Service\Validation\Attribute\ValidateIsoWeekForYear;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateSummaryPeriod;

readonly class SummaryRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidateNotNull]
        #[ValidateEnumValue(ExpenseSummaryView::class)]
        #[ValidateSummaryPeriod]
        public ?string $view = null,
        #[FromQuery]
        #[ValidateNotNull]
        #[ValidateIntegerString(
            min: ExpenseCalculatorLimits::MIN_YEAR,
            max: ExpenseCalculatorLimits::MAX_YEAR,
        )]
        public ?string $year = null,
        #[FromQuery]
        #[ValidateIntegerString(
            min: ExpenseCalculatorLimits::MIN_MONTH,
            max: ExpenseCalculatorLimits::MAX_MONTH,
        )]
        public ?string $month = null,
        #[FromQuery]
        #[ValidateIntegerString(
            min: ExpenseCalculatorLimits::MIN_WEEK,
            max: ExpenseCalculatorLimits::MAX_WEEK,
        )]
        #[ValidateIsoWeekForYear]
        public ?string $week = null,
    ) {
        parent::__construct($rawRequest);
    }
}

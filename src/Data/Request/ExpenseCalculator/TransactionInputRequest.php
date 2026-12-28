<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\ExpenseCalculator;

use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Data\Constant\ExpenseTransactionType;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Validation\Attribute\ValidateAnnualDay;
use SmolCms\Service\Validation\Attribute\ValidateCalendarDate;
use SmolCms\Service\Validation\Attribute\ValidateDateNotBefore;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateOnceFrequency;
use SmolCms\Service\Validation\Attribute\ValidateRange;
use SmolCms\Service\Validation\Attribute\ValidateRecurrenceFields;

readonly class TransactionInputRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateRange(
            min: ExpenseCalculatorLimits::MIN_AMOUNT_CENTS,
            max: ExpenseCalculatorLimits::MAX_AMOUNT_CENTS,
        )]
        public ?int $amountCents,
        #[ValidateNotNull]
        #[ValidateEnumValue(ExpenseRecurrenceInterval::class)]
        #[ValidateRecurrenceFields]
        public ?string $interval,
        #[ValidateNotNull]
        #[ValidateCalendarDate]
        public ?string $startDate,
        #[ValidateNotNull]
        #[ValidateCalendarDate]
        #[ValidateDateNotBefore(property: 'startDate')]
        public ?string $endDate,
        #[ValidateEnumValue(ExpenseTransactionType::class)]
        public ?string $type = null,
        #[ValidateRange(
            min: ExpenseCalculatorLimits::MIN_FREQUENCY,
            max: ExpenseCalculatorLimits::MAX_FREQUENCY,
        )]
        #[ValidateOnceFrequency]
        public ?int $frequency = null,
        #[ValidateRange(
            min: ExpenseCalculatorLimits::MIN_DAY_OF_WEEK,
            max: ExpenseCalculatorLimits::MAX_DAY_OF_WEEK,
        )]
        public ?int $dayOfWeek = null,
        #[ValidateRange(
            min: ExpenseCalculatorLimits::MIN_DAY_OF_MONTH,
            max: ExpenseCalculatorLimits::MAX_DAY_OF_MONTH,
        )]
        #[ValidateAnnualDay]
        public ?int $dayOfMonth = null,
        #[ValidateRange(
            min: ExpenseCalculatorLimits::MIN_MONTH,
            max: ExpenseCalculatorLimits::MAX_MONTH,
        )]
        public ?int $month = null,
    ) {
        parent::__construct($rawRequest);
    }
}

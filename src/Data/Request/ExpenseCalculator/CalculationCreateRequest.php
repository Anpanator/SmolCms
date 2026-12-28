<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\ExpenseCalculator;

use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\ExpenseCurrency;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class CalculationCreateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateStringSize(
            minLength: ExpenseCalculatorLimits::MIN_TITLE_LENGTH,
            maxLength: ExpenseCalculatorLimits::MAX_TITLE_LENGTH,
            trim: true,
        )]
        public ?string $title,
        #[ValidateEnumValue(ExpenseCurrency::class)]
        public ?string $currency = null,
    ) {
        parent::__construct($rawRequest);
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\ShareLink;

use SensitiveParameter;
use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\ExpenseCalculator\SummaryRequest;
use SmolCms\Data\Request\Request;

/**
 * Public shared summary query contract:
 * GET /api/shared/expense-calculator/summary?calculation=<id>&share=<token>
 * plus summary view/year/month/week parameters. Access fields fail through
 * share-link resolution as empty 404; summary fields inherit the normal
 * SummaryRequest validation rules and fail as empty 400.
 */
readonly class SharedExpenseSummaryRequest extends SummaryRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        public mixed $calculation = null,
        #[SensitiveParameter]
        #[FromQuery]
        public mixed $share = null,
        #[FromQuery]
        ?string $view = null,
        #[FromQuery]
        ?string $year = null,
        #[FromQuery]
        ?string $month = null,
        #[FromQuery]
        ?string $week = null,
    ) {
        parent::__construct($rawRequest, $view, $year, $month, $week);
    }
}

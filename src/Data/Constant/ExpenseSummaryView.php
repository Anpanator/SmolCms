<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

/** Summary view of the expense calculator. */
enum ExpenseSummaryView: string
{
    case ANNUAL = 'annual';
    case MONTHLY = 'monthly';
    case WEEKLY = 'weekly';
}

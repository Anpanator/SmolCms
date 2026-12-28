<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

/** Recurrence interval of an expense calculator transaction. */
enum ExpenseRecurrenceInterval: string
{
    case ONCE = 'once';
    case WEEKLY = 'weekly';
    case MONTHLY = 'monthly';
    case ANNUALLY = 'annually';
}

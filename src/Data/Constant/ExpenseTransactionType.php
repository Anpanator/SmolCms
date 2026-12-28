<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

/** Direction of an expense calculator transaction. */
enum ExpenseTransactionType: string
{
    case EXPENSE = 'expense';
    case INCOME = 'income';
}

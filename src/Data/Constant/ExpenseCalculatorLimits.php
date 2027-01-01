<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

/** Validation bounds shared by expense calculator persistence and services. */
final class ExpenseCalculatorLimits
{
    public const int MIN_TITLE_LENGTH = 1;
    public const int MAX_TITLE_LENGTH = 255;

    public const int MIN_AMOUNT_CENTS = 1;
    public const int MAX_AMOUNT_CENTS = 999_999_999;

    public const int MIN_FREQUENCY = 1;
    public const int MAX_FREQUENCY = 1000;

    public const int MIN_DAY_OF_WEEK = 1;
    public const int MAX_DAY_OF_WEEK = 7;

    public const int MIN_DAY_OF_MONTH = 1;
    public const int MAX_DAY_OF_MONTH = 31;

    public const int MIN_MONTH = 1;
    public const int MAX_MONTH = 12;

    public const int MIN_YEAR = 1;
    public const int MAX_YEAR = 9999;

    public const int MIN_WEEK = 1;
    public const int MAX_WEEK = 53;

    private function __construct()
    {
    }
}

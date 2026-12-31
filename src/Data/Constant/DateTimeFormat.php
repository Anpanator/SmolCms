<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

/**
 * The single date-time format for values written to the database and returned
 * by the API. SQLite stores dates as text, so every service uses this naive
 * wall-clock representation. APP_TIMEZONE pins the process timezone (UTC by
 * default).
 */
final class DateTimeFormat
{
    public const string SQL = 'Y-m-d H:i:s';
    public const string DATE = 'Y-m-d';

    private function __construct()
    {
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use DateTime;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\TestUtils\SimpleTestCase;

class DateTimeFormatTest extends SimpleTestCase
{
    public function testSqlFormatRendersTheCanonicalDateTimeShape(): void
    {
        $date = new DateTime('2024-02-03 04:05:06');

        self::assertSame('2024-02-03 04:05:06', $date->format(DateTimeFormat::SQL));
    }

    public function testApplicationTimezoneIsPinnedExplicitly(): void
    {
        self::assertTrue(defined('APP_TIMEZONE'));
        self::assertSame('UTC', APP_TIMEZONE);
        self::assertSame(APP_TIMEZONE, date_default_timezone_get());
    }
}

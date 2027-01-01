<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation;

use DateTimeImmutable;
use DateTimeZone;
use SmolCms\Service\Validation\CalendarDate;
use SmolCms\TestUtils\SimpleTestCase;

class CalendarDateTest extends SimpleTestCase
{
    public function testTryParseAcceptsRealCalendarDatesIncludingBounds(): void
    {
        foreach ([
            '2024-02-29',
            '2000-02-29',
            '2023-12-31',
            '0000-01-01',
            '9999-12-31',
        ] as $value) {
            $date = CalendarDate::tryParse($value);
            self::assertInstanceOf(DateTimeImmutable::class, $date, $value);
            self::assertSame($value, CalendarDate::format($date), $value);
            self::assertSame('UTC', $date->getTimezone()->getName(), $value);
        }
    }

    public function testTryParseRejectsImpossibleMalformedAndOutOfRangeDates(): void
    {
        foreach ([
            '2026-02-29',
            '1900-02-29',
            '2026-04-31',
            '2026-13-01',
            '2026-00-10',
            '2026-01-00',
            '0000-00-00',
            '2026-1-1',
            '2026/01/01',
            '2026-01-01 12:00:00',
            ' 2026-01-01',
            '2026-01-01 ',
            "2026-01-01\n",
            "2026-01-01\0",
            '10000-01-01',
            '-001-01-01',
            '',
        ] as $value) {
            self::assertNull(CalendarDate::tryParse($value), var_export($value, true));
        }
    }

    public function testTryParseHonorsExplicitTimeZone(): void
    {
        $date = CalendarDate::tryParse('2024-02-29', new DateTimeZone('America/New_York'));

        self::assertNotNull($date);
        self::assertSame('America/New_York', $date->getTimezone()->getName());
        self::assertSame('2024-02-29 00:00:00', $date->format('Y-m-d H:i:s'));
        self::assertNull(CalendarDate::tryParse('2011-12-30', new DateTimeZone('Pacific/Apia')));
    }

    public function testTryParseUsesUtcRegardlessOfProcessTimeZone(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Pacific/Apia');
        try {
            $date = CalendarDate::tryParse('2011-12-30');
            self::assertNotNull($date);
            self::assertSame('UTC', $date->getTimezone()->getName());
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testMatchesFormatOnlyChecksTheCanonicalShape(): void
    {
        self::assertTrue(CalendarDate::matchesFormat('2026-02-30'));
        self::assertFalse(CalendarDate::matchesFormat('2026-2-30'));
        self::assertFalse(CalendarDate::matchesFormat('2026-02-30 '));
    }

    public function testFormatRendersTheCalendarDate(): void
    {
        $date = new DateTimeImmutable('2024-02-29 15:30:00', new DateTimeZone('UTC'));

        self::assertSame('2024-02-29', CalendarDate::format($date));
    }
}

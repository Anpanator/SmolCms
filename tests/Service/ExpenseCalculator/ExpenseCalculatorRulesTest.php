<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\ExpenseCalculator;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Data\Constant\ExpenseSummaryView;
use SmolCms\Data\Constant\ExpenseTransactionType;
use SmolCms\Service\ExpenseCalculator\ExpenseCalculatorRules;
use SmolCms\TestUtils\SimpleTestCase;

class ExpenseCalculatorRulesTest extends SimpleTestCase
{
    public function testParsesValidTransactionInputWithDefaultsAndAllShapes(): void
    {
        self::assertSame(
            [
                'type' => ExpenseTransactionType::EXPENSE,
                'amountCents' => 1500,
                'interval' => ExpenseRecurrenceInterval::ONCE,
                'frequency' => 1,
                'dayOfWeek' => null,
                'dayOfMonth' => null,
                'month' => null,
                'startDate' => '2026-01-01',
                'endDate' => '2026-01-01',
            ],
            ExpenseCalculatorRules::parseTransactionInput(self::validInput()),
        );

        $weekly = ExpenseCalculatorRules::parseTransactionInput(self::validInput([
            'type' => ExpenseTransactionType::INCOME,
            'amountCents' => ExpenseCalculatorLimits::MAX_AMOUNT_CENTS,
            'interval' => ExpenseRecurrenceInterval::WEEKLY,
            'frequency' => ExpenseCalculatorLimits::MAX_FREQUENCY,
            'dayOfWeek' => ExpenseCalculatorLimits::MAX_DAY_OF_WEEK,
            'startDate' => '2026-01-01',
            'endDate' => '2026-12-31',
        ]));
        self::assertSame(ExpenseTransactionType::INCOME, $weekly['type']);
        self::assertSame(ExpenseRecurrenceInterval::WEEKLY, $weekly['interval']);
        self::assertSame(ExpenseCalculatorLimits::MAX_FREQUENCY, $weekly['frequency']);
        self::assertSame(ExpenseCalculatorLimits::MAX_DAY_OF_WEEK, $weekly['dayOfWeek']);

        $monthly = ExpenseCalculatorRules::parseTransactionInput(self::validInput([
            'interval' => 'monthly',
            'dayOfMonth' => ExpenseCalculatorLimits::MAX_DAY_OF_MONTH,
        ]));
        self::assertSame(ExpenseCalculatorLimits::MAX_DAY_OF_MONTH, $monthly['dayOfMonth']);

        $annual = ExpenseCalculatorRules::parseTransactionInput(self::validInput([
            'interval' => 'annually',
            'frequency' => 2,
            'month' => 2,
            'dayOfMonth' => 29,
            'startDate' => '2024-02-29',
            'endDate' => '2028-02-29',
        ]));
        self::assertSame(2, $annual['month']);
        self::assertSame(29, $annual['dayOfMonth']);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('invalidTransactionInputProvider')]
    public function testRejectsInvalidTransactionInputWithStableMessages(
        array $overrides,
        string $expectedMessage,
    ): void {
        self::assertInvalid(
            $expectedMessage,
            fn(): array => ExpenseCalculatorRules::parseTransactionInput(self::validInput($overrides)),
        );
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidTransactionInputProvider(): array
    {
        return [
            'invalid type' => [
                ['type' => 'transfer'],
                "Unsupported transaction type 'transfer'.",
            ],
            'wrong type shape' => [
                ['type' => 1],
                'The type must be expense or income.',
            ],
            'amount zero' => [
                ['amountCents' => 0],
                'The amountCents must be an integer between 1 and 999999999.',
            ],
            'amount above maximum' => [
                ['amountCents' => ExpenseCalculatorLimits::MAX_AMOUNT_CENTS + 1],
                'The amountCents must be an integer between 1 and 999999999.',
            ],
            'invalid interval' => [
                ['interval' => 'daily'],
                "Unsupported recurrence interval 'daily'.",
            ],
            'missing interval' => [
                ['interval' => null],
                'A valid recurrence interval is required.',
            ],
            'frequency below minimum' => [
                ['interval' => 'weekly', 'dayOfWeek' => 1, 'frequency' => 0],
                'The frequency must be an integer between 1 and 1000.',
            ],
            'frequency above maximum' => [
                [
                    'interval' => 'weekly',
                    'dayOfWeek' => 1,
                    'frequency' => ExpenseCalculatorLimits::MAX_FREQUENCY + 1,
                ],
                'The frequency must be an integer between 1 and 1000.',
            ],
            'once frequency two' => [
                ['frequency' => 2],
                'A one-time transaction must have frequency 1.',
            ],
            'once with day of week' => [
                ['dayOfWeek' => 1],
                'The dayOfWeek must be null for a once transaction.',
            ],
            'weekly missing day of week' => [
                ['interval' => 'weekly'],
                'The dayOfWeek must be an integer between 1 and 7.',
            ],
            'monthly with day of week' => [
                ['interval' => 'monthly', 'dayOfMonth' => 1, 'dayOfWeek' => 1],
                'The dayOfWeek must be null for a monthly transaction.',
            ],
            'annual missing month' => [
                ['interval' => 'annually', 'dayOfMonth' => 15],
                'The month must be an integer between 1 and 12.',
            ],
            'annual month outside range' => [
                ['interval' => 'annually', 'month' => 13, 'dayOfMonth' => 15],
                'The month must be an integer between 1 and 12.',
            ],
            'annual February 30' => [
                ['interval' => 'annually', 'month' => 2, 'dayOfMonth' => 30],
                'The dayOfMonth must be an integer between 1 and 29.',
            ],
            'annual April 31' => [
                ['interval' => 'annually', 'month' => 4, 'dayOfMonth' => 31],
                'The dayOfMonth must be an integer between 1 and 30.',
            ],
            'invalid start date' => [
                ['startDate' => '2026-02-29'],
                'The startDate must be a valid YYYY-MM-DD date.',
            ],
            'invalid end date' => [
                ['endDate' => '2026-04-31'],
                'The endDate must be a valid YYYY-MM-DD date.',
            ],
            'end before start' => [
                ['startDate' => '2026-02-01', 'endDate' => '2026-01-31'],
                'The end date must not be before the start date.',
            ],
        ];
    }

    #[DataProvider('validStoredRecurrenceProvider')]
    public function testAcceptsValidStoredRecurrences(
        ExpenseRecurrenceInterval $interval,
        int $frequency,
        ?int $dayOfWeek,
        ?int $dayOfMonth,
        ?int $month,
    ): void {
        ExpenseCalculatorRules::assertValidStoredRecurrence(
            $interval,
            $frequency,
            $dayOfWeek,
            $dayOfMonth,
            $month,
        );
        self::assertTrue(true);
    }

    /**
     * @return array<string, array{0: ExpenseRecurrenceInterval, 1: int, 2: ?int, 3: ?int, 4: ?int}>
     */
    public static function validStoredRecurrenceProvider(): array
    {
        return [
            'once' => [ExpenseRecurrenceInterval::ONCE, 1, null, null, null],
            'weekly' => [ExpenseRecurrenceInterval::WEEKLY, ExpenseCalculatorLimits::MAX_FREQUENCY, 7, null, null],
            'monthly' => [ExpenseRecurrenceInterval::MONTHLY, 1, null, 31, null],
            'annual leap day' => [ExpenseRecurrenceInterval::ANNUALLY, 2, null, 29, 2],
        ];
    }

    /**
     * @param array{0: ExpenseRecurrenceInterval, 1: int, 2: ?int, 3: ?int, 4: ?int} $row
     */
    #[DataProvider('invalidStoredRecurrenceProvider')]
    public function testRejectsInvalidStoredRecurrences(
        array $row,
        string $expectedMessage,
    ): void {
        self::assertInvalid(
            $expectedMessage,
            static function () use ($row): void {
                ExpenseCalculatorRules::assertValidStoredRecurrence(...$row);
            },
        );
    }

    /**
     * @return array<string, array{0: array{0: ExpenseRecurrenceInterval, 1: int, 2: ?int, 3: ?int, 4: ?int}, 1: string}>
     */
    public static function invalidStoredRecurrenceProvider(): array
    {
        return [
            'frequency below minimum' => [
                [ExpenseRecurrenceInterval::ONCE, 0, null, null, null],
                'Recurrence frequency must be at least 1.',
            ],
            'frequency above maximum' => [
                [
                    ExpenseRecurrenceInterval::WEEKLY,
                    ExpenseCalculatorLimits::MAX_FREQUENCY + 1,
                    1,
                    null,
                    null,
                ],
                'Recurrence frequency must be at most 1000.',
            ],
            'once frequency two' => [
                [ExpenseRecurrenceInterval::ONCE, 2, null, null, null],
                'A one-time transaction must have frequency 1.',
            ],
            'once with day of week' => [
                [ExpenseRecurrenceInterval::ONCE, 1, 1, null, null],
                'The dayOfWeek must be null for a once transaction.',
            ],
            'weekly missing day of week' => [
                [ExpenseRecurrenceInterval::WEEKLY, 1, null, null, null],
                'The day of week must be between 1 and 7.',
            ],
            'weekly with day of month' => [
                [ExpenseRecurrenceInterval::WEEKLY, 1, 1, 1, null],
                'The dayOfMonth must be null for a weekly transaction.',
            ],
            'monthly missing day of month' => [
                [ExpenseRecurrenceInterval::MONTHLY, 1, null, null, null],
                'The day of month must be between 1 and 31.',
            ],
            'monthly with month' => [
                [ExpenseRecurrenceInterval::MONTHLY, 1, null, 15, 1],
                'The month must be null for a monthly transaction.',
            ],
            'annual missing month' => [
                [ExpenseRecurrenceInterval::ANNUALLY, 1, null, 15, null],
                'The month must be between 1 and 12.',
            ],
            'annual month outside range' => [
                [ExpenseRecurrenceInterval::ANNUALLY, 1, null, 15, 13],
                'The month must be between 1 and 12.',
            ],
            'annual February 30' => [
                [ExpenseRecurrenceInterval::ANNUALLY, 1, null, 30, 2],
                'The day of month must be between 1 and 29.',
            ],
            'annual April 31' => [
                [ExpenseRecurrenceInterval::ANNUALLY, 1, null, 31, 4],
                'The day of month must be between 1 and 30.',
            ],
        ];
    }

    public function testStoredDateParsingAndOrderingShareCalendarRules(): void
    {
        $range = ExpenseCalculatorRules::parseStoredDateRange('2024-02-29', '2024-02-29');
        self::assertSame('2024-02-29', $range[0]->format('Y-m-d'));
        self::assertSame('2024-02-29', $range[1]->format('Y-m-d'));

        foreach (['2026-02-29', '2026-04-31', '2026-1-1', '2026/01/01'] as $invalid) {
            self::assertInvalid(
                "Invalid date '$invalid'; expected a valid YYYY-MM-DD date.",
                static fn(): DateTimeImmutable => ExpenseCalculatorRules::parseStoredDate($invalid),
            );
        }
        self::assertInvalid(
            'The end date must not be before the start date.',
            static fn(): array => ExpenseCalculatorRules::parseStoredDateRange('2026-02-01', '2026-01-31'),
        );
    }

    public function testSummaryPeriodRulesValidateViewYearAndPeriod(): void
    {
        self::assertSame(
            [
                'view' => ExpenseSummaryView::ANNUAL,
                'year' => 2026,
                'month' => null,
                'week' => null,
            ],
            ExpenseCalculatorRules::parseSummaryPeriod('annual', 2026),
        );
        self::assertSame(
            [
                'view' => ExpenseSummaryView::MONTHLY,
                'year' => 2024,
                'month' => 2,
                'week' => null,
            ],
            ExpenseCalculatorRules::parseSummaryPeriod('monthly', 2024, 2),
        );
        self::assertSame(
            [
                'view' => ExpenseSummaryView::WEEKLY,
                'year' => 2026,
                'month' => null,
                'week' => 53,
            ],
            ExpenseCalculatorRules::parseSummaryPeriod('weekly', 2026, null, 53),
        );

        $invalid = [
            ["Unsupported expense summary view 'quarterly'.", static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('quarterly', 2026)],
            ['The year must be between 1 and 9999.', static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('annual', 0)],
            ['The year must be between 1 and 9999.', static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('annual', 10_000)],
            ['A month is required for a monthly summary.', static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('monthly', 2026)],
            ['The month must be between 1 and 12.', static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('monthly', 2026, 13)],
            ['A week number is required for a weekly summary.', static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('weekly', 2026)],
            ['ISO week 53 does not exist in ISO year 2025.', static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('weekly', 2025, null, 53)],
            ['ISO week 54 does not exist in ISO year 2026.', static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('weekly', 2026, null, 54)],
            ['Summary period parameters must match the selected view.', static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('annual', 2026, 1)],
            ['Summary period parameters must match the selected view.', static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('annual', 2026, null, 1)],
            ['Summary period parameters must match the selected view.', static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('monthly', 2026, 1, 1)],
            ['Summary period parameters must match the selected view.', static fn(): array => ExpenseCalculatorRules::parseSummaryPeriod('weekly', 2026, 1, 1)],
        ];
        foreach ($invalid as [$message, $operation]) {
            self::assertInvalid($message, $operation);
        }
    }

    public function testPredicatesShareTheSameRuleSet(): void
    {
        self::assertTrue(ExpenseCalculatorRules::recurrenceFieldsMatch(
            ExpenseRecurrenceInterval::ONCE,
            null,
            null,
            null,
        ));
        self::assertFalse(ExpenseCalculatorRules::recurrenceFieldsMatch(
            ExpenseRecurrenceInterval::ONCE,
            1,
            null,
            null,
        ));
        self::assertTrue(ExpenseCalculatorRules::recurrenceFieldsMatch(
            ExpenseRecurrenceInterval::ANNUALLY,
            null,
            29,
            2,
        ));
        self::assertFalse(ExpenseCalculatorRules::recurrenceFieldsMatch(
            ExpenseRecurrenceInterval::WEEKLY,
            null,
            null,
            null,
        ));

        self::assertTrue(ExpenseCalculatorRules::onceFrequencyMatches(null));
        self::assertTrue(ExpenseCalculatorRules::onceFrequencyMatches(1));
        self::assertFalse(ExpenseCalculatorRules::onceFrequencyMatches(2));

        self::assertTrue(ExpenseCalculatorRules::isValidAnnualDay(29, 2));
        self::assertFalse(ExpenseCalculatorRules::isValidAnnualDay(30, 2));
        self::assertFalse(ExpenseCalculatorRules::isValidAnnualDay(31, 4));
        self::assertTrue(ExpenseCalculatorRules::isValidAnnualDay(31, 7));
        self::assertTrue(ExpenseCalculatorRules::isValidAnnualDay(31, 13));
        self::assertTrue(ExpenseCalculatorRules::isValidAnnualDay('31', 7));

        self::assertTrue(ExpenseCalculatorRules::summaryPeriodMatches(ExpenseSummaryView::ANNUAL, null, null));
        self::assertTrue(ExpenseCalculatorRules::summaryPeriodMatches(ExpenseSummaryView::MONTHLY, 1, null));
        self::assertFalse(ExpenseCalculatorRules::summaryPeriodMatches(ExpenseSummaryView::WEEKLY, 1, 1));

        self::assertTrue(ExpenseCalculatorRules::isoWeekExistsInYear(2026, 53));
        self::assertFalse(ExpenseCalculatorRules::isoWeekExistsInYear(2025, 53));
        self::assertFalse(ExpenseCalculatorRules::isoWeekExistsInYear(2026, 54));
    }

    public function testCalendarHelpersValidateBoundsAndLeapYears(): void
    {
        self::assertSame(29, ExpenseCalculatorRules::daysInMonth(2024, 2));
        self::assertSame(28, ExpenseCalculatorRules::daysInMonth(2025, 2));
        self::assertSame(53, ExpenseCalculatorRules::isoWeeksInYear(2026));
        self::assertSame(
            ['startDate' => '2024-02-01', 'endDate' => '2024-02-29'],
            ExpenseCalculatorRules::monthBounds(2024, 2),
        );
        self::assertSame(
            ['startDate' => '2026-12-28', 'endDate' => '2027-01-03'],
            ExpenseCalculatorRules::isoWeekBounds(2026, 53),
        );

        self::assertInvalid(
            'The month must be between 1 and 12.',
            static fn(): int => ExpenseCalculatorRules::daysInMonth(2026, 0),
        );
        self::assertInvalid(
            'The year must be between 1 and 9999.',
            static fn(): int => ExpenseCalculatorRules::isoWeeksInYear(0),
        );
        self::assertInvalid(
            'ISO week 53 does not exist in ISO year 2025.',
            static fn(): array => ExpenseCalculatorRules::isoWeekBounds(2025, 53),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function validInput(array $overrides = []): array
    {
        return [
            'amountCents' => 1500,
            'interval' => 'once',
            'frequency' => 1,
            'startDate' => '2026-01-01',
            'endDate' => '2026-01-01',
            ...$overrides,
        ];
    }

    private static function assertInvalid(string $expectedMessage, callable $operation): void
    {
        try {
            $operation();
        } catch (InvalidArgumentException $exception) {
            self::assertSame($expectedMessage, $exception->getMessage());
            return;
        }
        self::fail('Expected InvalidArgumentException was not thrown.');
    }
}

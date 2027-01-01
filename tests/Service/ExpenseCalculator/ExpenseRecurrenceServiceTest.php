<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\ExpenseCalculator;

use DateTime;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Data\Constant\ExpenseTransactionType;
use SmolCms\Data\Persistence\ExpenseTransactionEntity;
use SmolCms\Service\ExpenseCalculator\ExpenseRecurrenceService;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\SimpleTestCase;

class ExpenseRecurrenceServiceTest extends SimpleTestCase
{
    use AssertThrowsTrait;

    private ExpenseRecurrenceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ExpenseRecurrenceService();
    }

    public function testPeriodHelpersAndIsoWeekCounts(): void
    {
        self::assertSame(29, ExpenseRecurrenceService::daysInMonth(2024, 2));
        self::assertSame(28, ExpenseRecurrenceService::daysInMonth(2025, 2));
        self::assertSame(30, ExpenseRecurrenceService::daysInMonth(2024, 4));
        self::assertSame(31, ExpenseRecurrenceService::daysInMonth(2024, 12));

        self::assertSame(52, ExpenseRecurrenceService::isoWeeksInYear(2025));
        self::assertSame(53, ExpenseRecurrenceService::isoWeeksInYear(2026));

        self::assertSame(
            ['startDate' => '2024-02-01', 'endDate' => '2024-02-29'],
            ExpenseRecurrenceService::monthBounds(2024, 2),
        );
        self::assertSame(
            ['startDate' => '2025-02-01', 'endDate' => '2025-02-28'],
            ExpenseRecurrenceService::monthBounds(2025, 2),
        );
        self::assertSame(
            ['startDate' => '2026-12-01', 'endDate' => '2026-12-31'],
            ExpenseRecurrenceService::monthBounds(2026, 12),
        );

        self::assertSame(
            ['startDate' => '2025-12-29', 'endDate' => '2026-01-04'],
            ExpenseRecurrenceService::isoWeekBounds(2026, 1),
        );
        self::assertSame(
            ['startDate' => '2026-12-28', 'endDate' => '2027-01-03'],
            ExpenseRecurrenceService::isoWeekBounds(2026, 53),
        );
        self::assertSame(
            ['startDate' => '2024-12-30', 'endDate' => '2025-01-05'],
            ExpenseRecurrenceService::isoWeekBounds(2025, 1),
        );
    }

    public function testInvalidIsoWeekAndMonthBoundsAreRejected(): void
    {
        $calls = [
            static fn(): array => ExpenseRecurrenceService::isoWeekBounds(2025, 53),
            static fn(): array => ExpenseRecurrenceService::isoWeekBounds(2026, 54),
            static fn(): array => ExpenseRecurrenceService::isoWeekBounds(2026, 0),
            static fn(): array => ExpenseRecurrenceService::monthBounds(2026, 13),
            static fn(): int => ExpenseRecurrenceService::daysInMonth(2026, 0),
        ];
        foreach ($calls as $call) {
            $thrown = null;
            try {
                $call();
            } catch (InvalidArgumentException $exception) {
                $thrown = $exception;
            }
            self::assertInstanceOf(InvalidArgumentException::class, $thrown);
        }
    }

    public function testOnceOccurrenceUsesStartDateAndInclusiveRange(): void
    {
        $transaction = $this->transaction(
            id: 10,
            amountCents: 1234,
            startDate: '2026-03-15',
            endDate: '2026-03-15',
        );

        self::assertSame(
            [[
                'transactionId' => 10,
                'date' => '2026-03-15',
                'type' => 'expense',
                'amountCents' => 1234,
            ]],
            $this->service->occurrencesInRange($transaction, '2026-01-01', '2026-12-31'),
        );
        self::assertSame(
            [['transactionId' => 10, 'date' => '2026-03-15', 'type' => 'expense', 'amountCents' => 1234]],
            $this->service->occurrencesInRange($transaction, '2026-03-15', '2026-03-15'),
        );
        self::assertSame([], $this->service->occurrencesInRange($transaction, '2026-01-01', '2026-03-14'));
        self::assertSame([], $this->service->occurrencesInRange($transaction, '2026-03-16', '2026-12-31'));
    }

    public function testOnceWithFrequencyOtherThanOneIsRejected(): void
    {
        $transaction = $this->transaction(id: 16, frequency: 2, startDate: '2026-03-15', endDate: '2026-03-15');
        $this->expectException(InvalidArgumentException::class);
        $this->service->occurrencesInRange($transaction, '2026-01-01', '2026-12-31');
    }

    public function testWeeklySkipsCandidateBeforeMidPeriodStart(): void
    {
        $transaction = $this->transaction(
            id: 4,
            interval: ExpenseRecurrenceInterval::WEEKLY,
            frequency: 1,
            dayOfWeek: 1,
            startDate: '2026-01-07',
            endDate: '2026-01-31',
        );

        self::assertSame(
            ['2026-01-12', '2026-01-19', '2026-01-26'],
            $this->occurrencesDates($transaction, '2026-01-01', '2026-12-31'),
        );
        self::assertSame(
            ['2026-01-19'],
            $this->occurrencesDates($transaction, '2026-01-15', '2026-01-25'),
        );

        $afterStartDay = $this->transaction(
            id: 5,
            interval: ExpenseRecurrenceInterval::WEEKLY,
            frequency: 1,
            dayOfWeek: 7,
            startDate: '2026-01-07',
            endDate: '2026-01-18',
        );
        self::assertSame(
            ['2026-01-11', '2026-01-18'],
            $this->occurrencesDates($afterStartDay, '2026-01-01', '2026-12-31'),
        );
    }

    public function testWeeklyFrequencyTwoCrossesYearBoundaryInclusively(): void
    {
        $transaction = $this->transaction(
            id: 6,
            interval: ExpenseRecurrenceInterval::WEEKLY,
            frequency: 2,
            dayOfWeek: 1,
            startDate: '2025-12-29',
            endDate: '2026-01-26',
        );

        self::assertSame(
            ['2025-12-29', '2026-01-12', '2026-01-26'],
            $this->occurrencesDates($transaction, '2025-01-01', '2026-12-31'),
        );
    }

    public function testMonthlyClampsLeapAndNonLeapMonthEnds(): void
    {
        $leap = $this->transaction(
            id: 7,
            interval: ExpenseRecurrenceInterval::MONTHLY,
            frequency: 1,
            dayOfMonth: 31,
            startDate: '2024-01-31',
            endDate: '2024-05-31',
        );
        self::assertSame(
            ['2024-01-31', '2024-02-29', '2024-03-31', '2024-04-30', '2024-05-31'],
            $this->occurrencesDates($leap, '2024-01-01', '2024-12-31'),
        );

        $nonLeap = $this->transaction(
            id: 8,
            interval: ExpenseRecurrenceInterval::MONTHLY,
            frequency: 1,
            dayOfMonth: 31,
            startDate: '2025-01-31',
            endDate: '2025-04-30',
        );
        self::assertSame(
            ['2025-01-31', '2025-02-28', '2025-03-31', '2025-04-30'],
            $this->occurrencesDates($nonLeap, '2025-01-01', '2025-12-31'),
        );
    }

    public function testMonthlyFrequencyTwoCrossesYearBoundary(): void
    {
        $transaction = $this->transaction(
            id: 9,
            interval: ExpenseRecurrenceInterval::MONTHLY,
            frequency: 2,
            dayOfMonth: 20,
            startDate: '2025-11-20',
            endDate: '2026-04-30',
        );

        self::assertSame(
            ['2025-11-20', '2026-01-20', '2026-03-20'],
            $this->occurrencesDates($transaction, '2025-01-01', '2026-12-31'),
        );
    }

    public function testMonthlySkipsEarlierCandidateInStartMonth(): void
    {
        $transaction = $this->transaction(
            id: 11,
            interval: ExpenseRecurrenceInterval::MONTHLY,
            frequency: 1,
            dayOfMonth: 5,
            startDate: '2026-01-20',
            endDate: '2026-03-05',
        );

        self::assertSame(
            ['2026-02-05', '2026-03-05'],
            $this->occurrencesDates($transaction, '2026-01-01', '2026-12-31'),
        );
    }

    public function testAnnualClampsLeapDayAndRespectsFrequency(): void
    {
        $leapDay = $this->transaction(
            id: 12,
            interval: ExpenseRecurrenceInterval::ANNUALLY,
            frequency: 1,
            dayOfMonth: 29,
            month: 2,
            startDate: '2024-02-29',
            endDate: '2028-12-31',
        );
        self::assertSame(
            ['2024-02-29', '2025-02-28', '2026-02-28', '2027-02-28', '2028-02-29'],
            $this->occurrencesDates($leapDay, '2024-01-01', '2028-12-31'),
        );

        $midPeriodStart = $this->transaction(
            id: 13,
            interval: ExpenseRecurrenceInterval::ANNUALLY,
            frequency: 1,
            dayOfMonth: 29,
            month: 2,
            startDate: '2024-03-01',
            endDate: '2028-12-31',
        );
        self::assertSame(
            ['2025-02-28', '2026-02-28', '2027-02-28', '2028-02-29'],
            $this->occurrencesDates($midPeriodStart, '2024-01-01', '2028-12-31'),
        );

        $everyOtherYear = $this->transaction(
            id: 14,
            interval: ExpenseRecurrenceInterval::ANNUALLY,
            frequency: 2,
            dayOfMonth: 15,
            month: 6,
            startDate: '2023-03-01',
            endDate: '2028-12-31',
        );
        self::assertSame(
            ['2023-06-15', '2025-06-15', '2027-06-15'],
            $this->occurrencesDates($everyOtherYear, '2023-01-01', '2028-12-31'),
        );
    }

    public function testWideDateSpanQueriesOnlyRelevantPeriods(): void
    {
        $transaction = $this->transaction(
            id: 15,
            interval: ExpenseRecurrenceInterval::MONTHLY,
            frequency: 3,
            dayOfMonth: 15,
            startDate: '1900-01-15',
            endDate: '9999-12-31',
        );

        self::assertSame(
            ['2026-01-15', '2026-04-15', '2026-07-15', '2026-10-15'],
            $this->occurrencesDates($transaction, '2026-01-01', '2026-12-31'),
        );
    }

    public function testOccurrencesAreSortedByDateThenTransactionId(): void
    {
        $late = $this->transaction(id: 9, startDate: '2026-01-12', endDate: '2026-01-12');
        $weekly = $this->transaction(
            id: 3,
            interval: ExpenseRecurrenceInterval::WEEKLY,
            dayOfWeek: 1,
            startDate: '2026-01-05',
            endDate: '2026-01-26',
        );
        $early = $this->transaction(id: 1, startDate: '2026-01-12', endDate: '2026-01-12');
        $sameDayLateId = $this->transaction(id: 5, startDate: '2026-01-05', endDate: '2026-01-05');

        $summary = $this->service->summarize(
            [$late, $weekly, $early, $sameDayLateId],
            ExpenseRecurrenceService::VIEW_MONTHLY,
            2026,
            month: 1,
        );
        self::assertSame(
            [
                '2026-01-05#3',
                '2026-01-05#5',
                '2026-01-12#1',
                '2026-01-12#3',
                '2026-01-12#9',
                '2026-01-19#3',
                '2026-01-26#3',
            ],
            $summary['periods'][0]['occurrences']
                |> array_map(self::occurrenceKey(...), ?),
        );
    }

    public function testSummarizeWeeklyReturnsExactShapeAndNegativeNetTotals(): void
    {
        $income = $this->transaction(
            id: 1,
            type: ExpenseTransactionType::INCOME,
            amountCents: 5000,
            startDate: '2025-12-31',
            endDate: '2025-12-31',
        );
        $expense = $this->transaction(id: 2, amountCents: 12000, startDate: '2026-01-02', endDate: '2026-01-02');
        $boundaryExpense = $this->transaction(
            id: 3,
            amountCents: 3000,
            startDate: '2026-01-04',
            endDate: '2026-01-04',
        );
        $outside = $this->transaction(id: 4, startDate: '2026-01-05', endDate: '2026-01-05');

        $summary = $this->service->summarize(
            [$expense, $income, $outside, $boundaryExpense],
            ExpenseRecurrenceService::VIEW_WEEKLY,
            2026,
            week: 1,
        );

        self::assertSame(
            [
                'view' => 'weekly',
                'periods' => [
                    [
                        'isoYear' => 2026,
                        'weekNumber' => 1,
                        'startDate' => '2025-12-29',
                        'endDate' => '2026-01-04',
                        'occurrences' => [
                            [
                                'transactionId' => 1,
                                'date' => '2025-12-31',
                                'type' => 'income',
                                'amountCents' => 5000,
                            ],
                            [
                                'transactionId' => 2,
                                'date' => '2026-01-02',
                                'type' => 'expense',
                                'amountCents' => 12000,
                            ],
                            [
                                'transactionId' => 3,
                                'date' => '2026-01-04',
                                'type' => 'expense',
                                'amountCents' => 3000,
                            ],
                        ],
                        'totals' => [
                            'incomeCents' => 5000,
                            'expenseCents' => 15000,
                            'netCents' => -10000,
                        ],
                    ],
                ],
                'total' => [
                    'incomeCents' => 5000,
                    'expenseCents' => 15000,
                    'netCents' => -10000,
                ],
            ],
            $summary,
        );
    }

    public function testSummarizeWeeklyIncludesWeek53DatesInAdjacentCalendarYear(): void
    {
        $transaction = $this->transaction(id: 20, startDate: '2027-01-01', endDate: '2027-01-01');
        $summary = $this->service->summarize(
            [$transaction],
            ExpenseRecurrenceService::VIEW_WEEKLY,
            2026,
            week: 53,
        );

        self::assertSame('2026-12-28', $summary['periods'][0]['startDate']);
        self::assertSame('2027-01-03', $summary['periods'][0]['endDate']);
        self::assertSame(
            [['transactionId' => 20, 'date' => '2027-01-01', 'type' => 'expense', 'amountCents' => 1500]],
            $summary['periods'][0]['occurrences'],
        );
    }

    public function testSummarizeMonthlyReturnsPeriodBoundsAndTotals(): void
    {
        $income = $this->transaction(
            id: 21,
            type: ExpenseTransactionType::INCOME,
            amountCents: 9000,
            interval: ExpenseRecurrenceInterval::MONTHLY,
            dayOfMonth: 31,
            startDate: '2024-01-31',
            endDate: '2024-12-31',
        );
        $boundary = $this->transaction(id: 22, amountCents: 2000, startDate: '2024-02-01', endDate: '2024-02-01');
        $outside = $this->transaction(id: 23, amountCents: 800, startDate: '2024-03-01', endDate: '2024-03-01');

        $summary = $this->service->summarize(
            [$outside, $income, $boundary],
            ExpenseRecurrenceService::VIEW_MONTHLY,
            2024,
            month: 2,
        );

        self::assertSame(
            [
                'view' => 'monthly',
                'periods' => [
                    [
                        'year' => 2024,
                        'month' => 2,
                        'startDate' => '2024-02-01',
                        'endDate' => '2024-02-29',
                        'occurrences' => [
                            [
                                'transactionId' => 22,
                                'date' => '2024-02-01',
                                'type' => 'expense',
                                'amountCents' => 2000,
                            ],
                            [
                                'transactionId' => 21,
                                'date' => '2024-02-29',
                                'type' => 'income',
                                'amountCents' => 9000,
                            ],
                        ],
                        'totals' => [
                            'incomeCents' => 9000,
                            'expenseCents' => 2000,
                            'netCents' => 7000,
                        ],
                    ],
                ],
                'total' => [
                    'incomeCents' => 9000,
                    'expenseCents' => 2000,
                    'netCents' => 7000,
                ],
            ],
            $summary,
        );
    }

    public function testSummarizeWithNoOccurrencesReturnsZeroTotals(): void
    {
        $weekly = $this->service->summarize([], ExpenseRecurrenceService::VIEW_WEEKLY, 2026, week: 1);
        self::assertSame([], $weekly['periods'][0]['occurrences']);
        self::assertSame(['incomeCents' => 0, 'expenseCents' => 0, 'netCents' => 0], $weekly['total']);

        $monthly = $this->service->summarize([], ExpenseRecurrenceService::VIEW_MONTHLY, 2026, month: 2);
        self::assertSame([], $monthly['periods'][0]['occurrences']);
        self::assertSame(['incomeCents' => 0, 'expenseCents' => 0, 'netCents' => 0], $monthly['total']);
    }

    public function testSummarizeAnnualBuildsAllIsoWeeksWithoutPeriodTotals(): void
    {
        $newYearIncome = $this->transaction(
            id: 30,
            type: ExpenseTransactionType::INCOME,
            amountCents: 2000,
            startDate: '2025-12-31',
            endDate: '2025-12-31',
        );
        $nextYearExpense = $this->transaction(
            id: 31,
            amountCents: 1500,
            startDate: '2027-01-02',
            endDate: '2027-01-02',
        );
        $everyOtherMonth = $this->transaction(
            id: 32,
            amountCents: 700,
            interval: ExpenseRecurrenceInterval::MONTHLY,
            frequency: 2,
            dayOfMonth: 15,
            startDate: '2025-11-15',
            endDate: '2026-12-31',
        );

        $summary = $this->service->summarize(
            [$everyOtherMonth, $nextYearExpense, $newYearIncome],
            ExpenseRecurrenceService::VIEW_ANNUAL,
            2026,
        );

        self::assertSame('annual', $summary['view']);
        self::assertCount(53, $summary['periods']);
        self::assertSame(range(1, 53), array_column($summary['periods'], 'weekNumber'));
        self::assertSame(
            ['isoYear', 'weekNumber', 'startDate', 'endDate', 'occurrences'],
            array_keys($summary['periods'][0]),
        );
        self::assertSame(
            ['isoYear', 'weekNumber', 'startDate', 'endDate', 'occurrences'],
            array_keys($summary['periods'][52]),
        );
        self::assertSame(['isoYear' => 2026, 'weekNumber' => 1], [
            'isoYear' => $summary['periods'][0]['isoYear'],
            'weekNumber' => $summary['periods'][0]['weekNumber'],
        ]);
        self::assertSame('2025-12-29', $summary['periods'][0]['startDate']);
        self::assertSame('2026-01-04', $summary['periods'][0]['endDate']);
        self::assertSame('2026-12-28', $summary['periods'][52]['startDate']);
        self::assertSame('2027-01-03', $summary['periods'][52]['endDate']);

        self::assertSame(
            [['transactionId' => 30, 'date' => '2025-12-31', 'type' => 'income', 'amountCents' => 2000]],
            $summary['periods'][0]['occurrences'],
        );
        self::assertSame(
            [['transactionId' => 31, 'date' => '2027-01-02', 'type' => 'expense', 'amountCents' => 1500]],
            $summary['periods'][52]['occurrences'],
        );
        self::assertSame(
            [
                'incomeCents' => 2000,
                'expenseCents' => 5700,
                'netCents' => -3700,
            ],
            $summary['total'],
        );
    }

    public function testSummarizeAnnualUsesFiftyTwoWeeksForShortIsoYear(): void
    {
        $summary = $this->service->summarize([], ExpenseRecurrenceService::VIEW_ANNUAL, 2025);

        self::assertCount(52, $summary['periods']);
        self::assertSame(52, $summary['periods'][51]['weekNumber']);
        self::assertSame('2024-12-30', $summary['periods'][0]['startDate']);
        self::assertSame('2025-01-05', $summary['periods'][0]['endDate']);
        self::assertSame('2025-12-22', $summary['periods'][51]['startDate']);
        self::assertSame('2025-12-28', $summary['periods'][51]['endDate']);
        self::assertSame(['incomeCents' => 0, 'expenseCents' => 0, 'netCents' => 0], $summary['total']);
    }

    public function testInvalidWeekIsRejectedByWeeklySummary(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->summarize([], ExpenseRecurrenceService::VIEW_WEEKLY, 2025, week: 53);
    }

    public function testMissingWeekIsRejectedByWeeklySummary(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->summarize([], ExpenseRecurrenceService::VIEW_WEEKLY, 2026);
    }

    public function testMissingMonthIsRejectedByMonthlySummary(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->summarize([], ExpenseRecurrenceService::VIEW_MONTHLY, 2026);
    }

    public function testInvalidViewIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->summarize([], 'quarterly', 2026);
    }

    public function testIrrelevantPeriodParametersAreRejectedBySummary(): void
    {
        $invalidCalls = [
            fn(): array => $this->service->summarize(
                [],
                ExpenseRecurrenceService::VIEW_ANNUAL,
                2026,
                month: 1,
            ),
            fn(): array => $this->service->summarize(
                [],
                ExpenseRecurrenceService::VIEW_ANNUAL,
                2026,
                week: 1,
            ),
            fn(): array => $this->service->summarize(
                [],
                ExpenseRecurrenceService::VIEW_ANNUAL,
                2026,
                month: 1,
                week: 1,
            ),
            fn(): array => $this->service->summarize(
                [],
                ExpenseRecurrenceService::VIEW_MONTHLY,
                2026,
                month: 1,
                week: 1,
            ),
            fn(): array => $this->service->summarize(
                [],
                ExpenseRecurrenceService::VIEW_WEEKLY,
                2026,
                month: 1,
                week: 1,
            ),
            fn(): array => $this->service->summarize(
                [],
                ExpenseRecurrenceService::VIEW_MONTHLY,
                2026,
                month: 13,
            ),
        ];
        foreach ($invalidCalls as $call) {
            $this->assertThrows(InvalidArgumentException::class, $call);
        }
    }

    public function testInvalidStoredRowsAreRejectedDuringExpansionAndSummary(): void
    {
        $invalidTransactions = [
            'annual February 30' => $this->transaction(
                id: 40,
                interval: ExpenseRecurrenceInterval::ANNUALLY,
                dayOfMonth: 30,
                month: 2,
                startDate: '2024-01-01',
                endDate: '2024-12-31',
            ),
            'annual April 31' => $this->transaction(
                id: 41,
                interval: ExpenseRecurrenceInterval::ANNUALLY,
                dayOfMonth: 31,
                month: 4,
                startDate: '2024-01-01',
                endDate: '2024-12-31',
            ),
            'frequency below minimum' => $this->transaction(id: 42, frequency: 0),
            'frequency above maximum' => $this->transaction(
                id: 43,
                interval: ExpenseRecurrenceInterval::WEEKLY,
                frequency: ExpenseCalculatorLimits::MAX_FREQUENCY + 1,
                dayOfWeek: 1,
            ),
            'once with day field' => $this->transaction(id: 44, dayOfWeek: 1),
            'weekly missing day of week' => $this->transaction(
                id: 45,
                interval: ExpenseRecurrenceInterval::WEEKLY,
            ),
            'weekly with day of month' => $this->transaction(
                id: 46,
                interval: ExpenseRecurrenceInterval::WEEKLY,
                dayOfWeek: 1,
                dayOfMonth: 1,
            ),
            'monthly missing day of month' => $this->transaction(
                id: 47,
                interval: ExpenseRecurrenceInterval::MONTHLY,
            ),
            'annual missing month' => $this->transaction(
                id: 48,
                interval: ExpenseRecurrenceInterval::ANNUALLY,
                dayOfMonth: 15,
            ),
            'invalid stored start date' => $this->transaction(
                id: 49,
                startDate: '2026-02-29',
                endDate: '2026-12-31',
            ),
            'end date before start date' => $this->transaction(
                id: 50,
                startDate: '2026-02-01',
                endDate: '2026-01-31',
            ),
        ];
        foreach ($invalidTransactions as $label => $transaction) {
            $this->assertThrows(
                InvalidArgumentException::class,
                fn(): array => $this->service->occurrencesInRange($transaction, '2026-01-01', '2026-12-31'),
            );
        }

        $february30 = $invalidTransactions['annual February 30'];
        $this->assertThrows(
            InvalidArgumentException::class,
            fn(): array => $this->service->summarize(
                [$february30],
                ExpenseRecurrenceService::VIEW_ANNUAL,
                2024,
            ),
        );
    }

    /**
     * @return list<string>
     */
    private function occurrencesDates(
        ExpenseTransactionEntity $transaction,
        string $from,
        string $to,
    ): array {
        return $this->service->occurrencesInRange($transaction, $from, $to)
            |> array_column(?, 'date');
    }

    /**
     * @param array{date: string, transactionId: ?int} $occurrence
     */
    private static function occurrenceKey(array $occurrence): string
    {
        return $occurrence['date'] . '#' . $occurrence['transactionId'];
    }

    private function transaction(
        int $id,
        ExpenseTransactionType $type = ExpenseTransactionType::EXPENSE,
        int $amountCents = 1500,
        ExpenseRecurrenceInterval $interval = ExpenseRecurrenceInterval::ONCE,
        int $frequency = 1,
        ?int $dayOfWeek = null,
        ?int $dayOfMonth = null,
        ?int $month = null,
        string $startDate = '2026-01-01',
        string $endDate = '2026-12-31',
    ): ExpenseTransactionEntity {
        $timestamp = new DateTime('2026-01-01 00:00:00', new DateTimeZone('UTC'));
        return new ExpenseTransactionEntity(
            id: $id,
            calculationId: 1,
            type: $type,
            amountCents: $amountCents,
            interval: $interval,
            frequency: $frequency,
            dayOfWeek: $dayOfWeek,
            dayOfMonth: $dayOfMonth,
            month: $month,
            startDate: $startDate,
            endDate: $endDate,
            created: $timestamp,
            updated: $timestamp,
        );
    }
}

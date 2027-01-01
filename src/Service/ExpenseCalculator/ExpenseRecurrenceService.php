<?php

declare(strict_types=1);

namespace SmolCms\Service\ExpenseCalculator;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Data\Constant\ExpenseSummaryView;
use SmolCms\Data\Constant\ExpenseTransactionType;
use SmolCms\Data\Persistence\ExpenseTransactionEntity;
use SmolCms\Service\Validation\CalendarDate;

/**
 * Expands expense calculator transactions into occurrences and builds weekly,
 * monthly, and annual summaries using date-only UTC arithmetic.
 */
final class ExpenseRecurrenceService
{
    public const string VIEW_WEEKLY = 'weekly';
    public const string VIEW_MONTHLY = 'monthly';
    public const string VIEW_ANNUAL = 'annual';

    /**
     * @return list<array{transactionId: ?int, date: string, type: string, amountCents: int}>
     */
    public function occurrencesInRange(ExpenseTransactionEntity $transaction, string $from, string $to): array
    {
        $fromDate = ExpenseCalculatorRules::parseStoredDate($from);
        $toDate = ExpenseCalculatorRules::parseStoredDate($to);
        if ($fromDate > $toDate) {
            return [];
        }

        [$startDate, $endDate] = ExpenseCalculatorRules::parseStoredDateRange(
            $transaction->getStartDate(),
            $transaction->getEndDate(),
        );
        ExpenseCalculatorRules::assertValidStoredRecurrence(
            $transaction->getInterval(),
            $transaction->getFrequency(),
            $transaction->getDayOfWeek(),
            $transaction->getDayOfMonth(),
            $transaction->getMonth(),
        );

        $rangeStart = $fromDate > $startDate ? $fromDate : $startDate;
        $rangeEnd = $toDate < $endDate ? $toDate : $endDate;
        if ($rangeStart > $rangeEnd) {
            return [];
        }

        $dates = match ($transaction->getInterval()) {
            ExpenseRecurrenceInterval::ONCE => self::onceDates($startDate, $rangeStart, $rangeEnd),
            ExpenseRecurrenceInterval::WEEKLY => self::weeklyDates($transaction, $startDate, $rangeStart, $rangeEnd),
            ExpenseRecurrenceInterval::MONTHLY => self::monthlyDates($transaction, $startDate, $rangeStart, $rangeEnd),
            ExpenseRecurrenceInterval::ANNUALLY => self::annualDates($transaction, $startDate, $rangeStart, $rangeEnd),
        };

        return $dates
            |> array_map(self::occurrence($transaction, ?), ?);
    }

    /**
     * @param list<ExpenseTransactionEntity> $transactions
     * @return array{
     *     view: string,
     *     periods: list<array<string, mixed>>,
     *     total: array{incomeCents: int, expenseCents: int, netCents: int}
     * }
     */
    public function summarize(
        array $transactions,
        string $view,
        int $year,
        ?int $month = null,
        ?int $week = null,
    ): array {
        $period = ExpenseCalculatorRules::parseSummaryPeriod($view, $year, $month, $week);

        return match ($period['view']) {
            ExpenseSummaryView::WEEKLY => $this->summarizeWeekly($transactions, $period['year'], $period['week']),
            ExpenseSummaryView::MONTHLY => $this->summarizeMonthly($transactions, $period['year'], $period['month']),
            ExpenseSummaryView::ANNUAL => $this->summarizeAnnual($transactions, $period['year']),
        };
    }

    public static function daysInMonth(int $year, int $month): int
    {
        return ExpenseCalculatorRules::daysInMonth($year, $month);
    }

    public static function isoWeeksInYear(int $isoYear): int
    {
        return ExpenseCalculatorRules::isoWeeksInYear($isoYear);
    }

    /**
     * @return array{startDate: string, endDate: string}
     */
    public static function isoWeekBounds(int $isoYear, int $weekNumber): array
    {
        return ExpenseCalculatorRules::isoWeekBounds($isoYear, $weekNumber);
    }

    /**
     * @return array{startDate: string, endDate: string}
     */
    public static function monthBounds(int $year, int $month): array
    {
        return ExpenseCalculatorRules::monthBounds($year, $month);
    }

    /**
     * @param list<ExpenseTransactionEntity> $transactions
     * @return array{
     *     view: string,
     *     periods: list<array<string, mixed>>,
     *     total: array{incomeCents: int, expenseCents: int, netCents: int}
     * }
     */
    private function summarizeWeekly(array $transactions, int $year, int $week): array
    {
        $bounds = self::isoWeekBounds($year, $week);
        $occurrences = $this->occurrencesForTransactions($transactions, $bounds['startDate'], $bounds['endDate']);
        $totals = self::totalsFor($occurrences);

        return [
            'view' => self::VIEW_WEEKLY,
            'periods' => [
                [
                    'isoYear' => $year,
                    'weekNumber' => $week,
                    'startDate' => $bounds['startDate'],
                    'endDate' => $bounds['endDate'],
                    'occurrences' => $occurrences,
                    'totals' => $totals,
                ],
            ],
            'total' => $totals,
        ];
    }

    /**
     * @param list<ExpenseTransactionEntity> $transactions
     * @return array{
     *     view: string,
     *     periods: list<array<string, mixed>>,
     *     total: array{incomeCents: int, expenseCents: int, netCents: int}
     * }
     */
    private function summarizeMonthly(array $transactions, int $year, int $month): array
    {
        $bounds = self::monthBounds($year, $month);
        $occurrences = $this->occurrencesForTransactions($transactions, $bounds['startDate'], $bounds['endDate']);
        $totals = self::totalsFor($occurrences);

        return [
            'view' => self::VIEW_MONTHLY,
            'periods' => [
                [
                    'year' => $year,
                    'month' => $month,
                    'startDate' => $bounds['startDate'],
                    'endDate' => $bounds['endDate'],
                    'occurrences' => $occurrences,
                    'totals' => $totals,
                ],
            ],
            'total' => $totals,
        ];
    }

    /**
     * @param list<ExpenseTransactionEntity> $transactions
     * @return array{
     *     view: string,
     *     periods: list<array<string, mixed>>,
     *     total: array{incomeCents: int, expenseCents: int, netCents: int}
     * }
     */
    private function summarizeAnnual(array $transactions, int $isoYear): array
    {
        $periods = [];
        $allOccurrences = [];
        for ($weekNumber = 1; $weekNumber <= self::isoWeeksInYear($isoYear); $weekNumber++) {
            $bounds = self::isoWeekBounds($isoYear, $weekNumber);
            $occurrences = $this->occurrencesForTransactions(
                $transactions,
                $bounds['startDate'],
                $bounds['endDate'],
            );
            array_push($allOccurrences, ...$occurrences);
            $periods[] = [
                'isoYear' => $isoYear,
                'weekNumber' => $weekNumber,
                'startDate' => $bounds['startDate'],
                'endDate' => $bounds['endDate'],
                'occurrences' => $occurrences,
            ];
        }

        return [
            'view' => self::VIEW_ANNUAL,
            'periods' => $periods,
            'total' => self::totalsFor($allOccurrences),
        ];
    }

    /**
     * @param list<ExpenseTransactionEntity> $transactions
     * @return list<array{transactionId: ?int, date: string, type: string, amountCents: int}>
     */
    private function occurrencesForTransactions(array $transactions, string $from, string $to): array
    {
        $occurrences = [];
        foreach ($transactions as $transaction) {
            array_push($occurrences, ...$this->occurrencesInRange($transaction, $from, $to));
        }
        usort($occurrences, self::compareOccurrences(...));
        return $occurrences;
    }

    /**
     * @return list<string>
     */
    private static function onceDates(
        DateTimeImmutable $startDate,
        DateTimeImmutable $rangeStart,
        DateTimeImmutable $rangeEnd,
    ): array {
        if ($startDate < $rangeStart || $startDate > $rangeEnd) {
            return [];
        }
        return [CalendarDate::format($startDate)];
    }

    /**
     * @return list<string>
     */
    private static function weeklyDates(
        ExpenseTransactionEntity $transaction,
        DateTimeImmutable $startDate,
        DateTimeImmutable $rangeStart,
        DateTimeImmutable $rangeEnd,
    ): array {
        $dayOfWeek = $transaction->getDayOfWeek();
        if ($dayOfWeek === null) {
            throw new InvalidArgumentException('A weekly transaction requires a day of week.');
        }

        $anchorWeekMonday = self::dayNumber($startDate) - ((int) $startDate->format('N') - 1);
        $rangeStartDay = self::dayNumber($rangeStart);
        $rangeEndDay = self::dayNumber($rangeEnd);
        $step = 7 * $transaction->getFrequency();

        $requiredMonday = $rangeStartDay - ($dayOfWeek - 1);
        $delta = $requiredMonday - $anchorWeekMonday;
        $firstPeriod = $delta > 0 ? intdiv($delta + $step - 1, $step) : 0;

        $dates = [];
        for ($period = $firstPeriod; ; $period++) {
            $candidateDay = $anchorWeekMonday + ($period * $step) + ($dayOfWeek - 1);
            if ($candidateDay > $rangeEndDay) {
                break;
            }
            $dates[] = CalendarDate::format(self::dateFromDayNumber($candidateDay));
        }
        return $dates;
    }

    /**
     * @return list<string>
     */
    private static function monthlyDates(
        ExpenseTransactionEntity $transaction,
        DateTimeImmutable $startDate,
        DateTimeImmutable $rangeStart,
        DateTimeImmutable $rangeEnd,
    ): array {
        $dayOfMonth = $transaction->getDayOfMonth();
        if ($dayOfMonth === null) {
            throw new InvalidArgumentException('A monthly transaction requires a day of month.');
        }

        $anchorMonth = ((int) $startDate->format('Y') * 12) + ((int) $startDate->format('n') - 1);
        $rangeStartMonth = ((int) $rangeStart->format('Y') * 12) + ((int) $rangeStart->format('n') - 1);
        $rangeEndMonth = ((int) $rangeEnd->format('Y') * 12) + ((int) $rangeEnd->format('n') - 1);
        $frequency = $transaction->getFrequency();

        $delta = $rangeStartMonth - $anchorMonth;
        $firstPeriod = $delta > 0 ? intdiv($delta + $frequency - 1, $frequency) : 0;

        $rangeStartString = CalendarDate::format($rangeStart);
        $rangeEndString = CalendarDate::format($rangeEnd);
        $dates = [];
        for ($period = $firstPeriod; ; $period++) {
            $monthIndex = $anchorMonth + ($period * $frequency);
            if ($monthIndex > $rangeEndMonth) {
                break;
            }
            $year = intdiv($monthIndex, 12);
            $month = ($monthIndex % 12) + 1;
            $day = min($dayOfMonth, self::daysInMonth($year, $month));
            $candidate = sprintf('%04d-%02d-%02d', $year, $month, $day);
            if ($candidate < $rangeStartString || $candidate > $rangeEndString) {
                continue;
            }
            $dates[] = $candidate;
        }
        return $dates;
    }

    /**
     * @return list<string>
     */
    private static function annualDates(
        ExpenseTransactionEntity $transaction,
        DateTimeImmutable $startDate,
        DateTimeImmutable $rangeStart,
        DateTimeImmutable $rangeEnd,
    ): array {
        $month = $transaction->getMonth();
        if ($month === null) {
            throw new InvalidArgumentException('An annual transaction requires a month.');
        }
        $dayOfMonth = $transaction->getDayOfMonth();
        if ($dayOfMonth === null) {
            throw new InvalidArgumentException('An annual transaction requires a day of month.');
        }

        $anchorYear = (int) $startDate->format('Y');
        $rangeStartYear = (int) $rangeStart->format('Y');
        $rangeEndYear = (int) $rangeEnd->format('Y');
        $frequency = $transaction->getFrequency();

        $delta = $rangeStartYear - $anchorYear;
        $firstPeriod = $delta > 0 ? intdiv($delta + $frequency - 1, $frequency) : 0;

        $rangeStartString = CalendarDate::format($rangeStart);
        $rangeEndString = CalendarDate::format($rangeEnd);
        $dates = [];
        for ($period = $firstPeriod; ; $period++) {
            $year = $anchorYear + ($period * $frequency);
            if ($year > $rangeEndYear) {
                break;
            }
            $day = min($dayOfMonth, self::daysInMonth($year, $month));
            $candidate = sprintf('%04d-%02d-%02d', $year, $month, $day);
            if ($candidate < $rangeStartString || $candidate > $rangeEndString) {
                continue;
            }
            $dates[] = $candidate;
        }
        return $dates;
    }

    /**
     * @return array{transactionId: ?int, date: string, type: string, amountCents: int}
     */
    private static function occurrence(ExpenseTransactionEntity $transaction, string $date): array
    {
        return [
            'transactionId' => $transaction->getId(),
            'date' => $date,
            'type' => $transaction->getType()->value,
            'amountCents' => $transaction->getAmountCents(),
        ];
    }

    /**
     * @param array{date: string, transactionId: ?int} $left
     * @param array{date: string, transactionId: ?int} $right
     */
    private static function compareOccurrences(array $left, array $right): int
    {
        $dateComparison = $left['date'] <=> $right['date'];
        if ($dateComparison !== 0) {
            return $dateComparison;
        }
        return ($left['transactionId'] ?? 0) <=> ($right['transactionId'] ?? 0);
    }

    /**
     * @param list<array{type: string, amountCents: int}> $occurrences
     * @return array{incomeCents: int, expenseCents: int, netCents: int}
     */
    private static function totalsFor(array $occurrences): array
    {
        $incomeCents = 0;
        $expenseCents = 0;
        foreach ($occurrences as $occurrence) {
            if ($occurrence['type'] === ExpenseTransactionType::INCOME->value) {
                $incomeCents += $occurrence['amountCents'];
            } else {
                $expenseCents += $occurrence['amountCents'];
            }
        }
        return [
            'incomeCents' => $incomeCents,
            'expenseCents' => $expenseCents,
            'netCents' => $incomeCents - $expenseCents,
        ];
    }

    private static function dayNumber(DateTimeImmutable $date): int
    {
        return intdiv($date->getTimestamp(), 86400);
    }

    private static function dateFromDayNumber(int $dayNumber): DateTimeImmutable
    {
        $epoch = new DateTimeImmutable('1970-01-01 00:00:00', new DateTimeZone('UTC'));
        return $epoch->modify(sprintf('%+d days', $dayNumber));
    }
}

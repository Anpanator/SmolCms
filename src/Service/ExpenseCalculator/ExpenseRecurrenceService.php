<?php

declare(strict_types=1);

namespace SmolCms\Service\ExpenseCalculator;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Data\Constant\ExpenseTransactionType;
use SmolCms\Data\Persistence\ExpenseTransactionEntity;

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
        $fromDate = self::parseDate($from);
        $toDate = self::parseDate($to);
        if ($fromDate > $toDate) {
            return [];
        }

        $startDate = self::parseDate($transaction->getStartDate());
        $endDate = self::parseDate($transaction->getEndDate());
        self::assertValidRecurrence($transaction);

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
        self::assertYear($year);

        return match ($view) {
            self::VIEW_WEEKLY => $this->summarizeWeekly($transactions, $year, $week),
            self::VIEW_MONTHLY => $this->summarizeMonthly($transactions, $year, $month),
            self::VIEW_ANNUAL => $this->summarizeAnnual($transactions, $year),
            default => throw new InvalidArgumentException("Unsupported expense summary view '$view'."),
        };
    }

    public static function daysInMonth(int $year, int $month): int
    {
        self::assertYear($year);
        self::assertInRange($month, ExpenseCalculatorLimits::MIN_MONTH, ExpenseCalculatorLimits::MAX_MONTH, 'month');
        return (int) self::parseDate(sprintf('%04d-%02d-01', $year, $month))->format('t');
    }

    public static function isoWeeksInYear(int $isoYear): int
    {
        self::assertYear($isoYear);
        return (int) self::parseDate(sprintf('%04d-12-28', $isoYear))->format('W');
    }

    /**
     * @return array{startDate: string, endDate: string}
     */
    public static function isoWeekBounds(int $isoYear, int $weekNumber): array
    {
        self::assertYear($isoYear);
        $weekCount = self::isoWeeksInYear($isoYear);
        if ($weekNumber < 1 || $weekNumber > $weekCount) {
            throw new InvalidArgumentException(
                "ISO week $weekNumber does not exist in ISO year $isoYear."
            );
        }

        $start = self::parseDate(sprintf('%04d-01-04', $isoYear))
            ->setISODate($isoYear, $weekNumber, 1);
        return [
            'startDate' => $start->format('Y-m-d'),
            'endDate' => $start->modify('+6 days')->format('Y-m-d'),
        ];
    }

    /**
     * @return array{startDate: string, endDate: string}
     */
    public static function monthBounds(int $year, int $month): array
    {
        self::assertYear($year);
        self::assertInRange($month, ExpenseCalculatorLimits::MIN_MONTH, ExpenseCalculatorLimits::MAX_MONTH, 'month');
        return [
            'startDate' => sprintf('%04d-%02d-01', $year, $month),
            'endDate' => sprintf('%04d-%02d-%02d', $year, $month, self::daysInMonth($year, $month)),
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
    private function summarizeWeekly(array $transactions, int $year, ?int $week): array
    {
        if ($week === null) {
            throw new InvalidArgumentException('A week number is required for a weekly summary.');
        }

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
    private function summarizeMonthly(array $transactions, int $year, ?int $month): array
    {
        if ($month === null) {
            throw new InvalidArgumentException('A month is required for a monthly summary.');
        }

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
        return [$startDate->format('Y-m-d')];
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
            $dates[] = self::dateFromDayNumber($candidateDay)->format('Y-m-d');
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

        $rangeStartString = $rangeStart->format('Y-m-d');
        $rangeEndString = $rangeEnd->format('Y-m-d');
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

        $rangeStartString = $rangeStart->format('Y-m-d');
        $rangeEndString = $rangeEnd->format('Y-m-d');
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

    private static function assertValidRecurrence(ExpenseTransactionEntity $transaction): void
    {
        $frequency = $transaction->getFrequency();
        if ($frequency < ExpenseCalculatorLimits::MIN_FREQUENCY) {
            throw new InvalidArgumentException('Recurrence frequency must be at least 1.');
        }

        $interval = $transaction->getInterval();
        if ($interval === ExpenseRecurrenceInterval::ONCE) {
            self::assertOnceFrequency($frequency);
            return;
        }
        if ($interval === ExpenseRecurrenceInterval::WEEKLY) {
            self::assertInRange(
                $transaction->getDayOfWeek(),
                ExpenseCalculatorLimits::MIN_DAY_OF_WEEK,
                ExpenseCalculatorLimits::MAX_DAY_OF_WEEK,
                'day of week',
            );
            return;
        }
        if ($interval === ExpenseRecurrenceInterval::MONTHLY) {
            self::assertInRange(
                $transaction->getDayOfMonth(),
                ExpenseCalculatorLimits::MIN_DAY_OF_MONTH,
                ExpenseCalculatorLimits::MAX_DAY_OF_MONTH,
                'day of month',
            );
            return;
        }
        self::assertAnnualConfiguration($transaction);
    }

    private static function assertOnceFrequency(int $frequency): void
    {
        if ($frequency !== 1) {
            throw new InvalidArgumentException('A one-time transaction must have frequency 1.');
        }
    }

    private static function assertAnnualConfiguration(ExpenseTransactionEntity $transaction): void
    {
        self::assertInRange(
            $transaction->getMonth(),
            ExpenseCalculatorLimits::MIN_MONTH,
            ExpenseCalculatorLimits::MAX_MONTH,
            'month',
        );
        self::assertInRange(
            $transaction->getDayOfMonth(),
            ExpenseCalculatorLimits::MIN_DAY_OF_MONTH,
            ExpenseCalculatorLimits::MAX_DAY_OF_MONTH,
            'day of month',
        );
    }

    private static function assertInRange(?int $value, int $min, int $max, string $name): void
    {
        if ($value === null || $value < $min || $value > $max) {
            throw new InvalidArgumentException("The $name must be between $min and $max.");
        }
    }

    private static function assertYear(int $year): void
    {
        if ($year < 1 || $year > 9999) {
            throw new InvalidArgumentException('The year must be between 1 and 9999.');
        }
    }

    private static function parseDate(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("Invalid date '$value'; expected a valid YYYY-MM-DD date.");
        }
        return $date;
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

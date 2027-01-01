<?php

declare(strict_types=1);

namespace SmolCms\Service\ExpenseCalculator;

use DateTimeImmutable;
use InvalidArgumentException;
use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Data\Constant\ExpenseSummaryView;
use SmolCms\Data\Constant\ExpenseTransactionType;
use SmolCms\Service\Validation\CalendarDate;
use SmolCms\Service\Validation\EnumValue;

/**
 * Single rule set for expense calculator transactions, recurrences, and summary
 * periods. Request validation attributes, service input parsing, and stored-row
 * expansion all use these rules so bounds, recurrence shapes, calendar checks,
 * and summary periods cannot drift between layers.
 */
final class ExpenseCalculatorRules
{
    public const int DEFAULT_FREQUENCY = 1;

    private const int LEAP_REFERENCE_YEAR = 2024;

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $input
     * @return array{
     *     type: ExpenseTransactionType,
     *     amountCents: int,
     *     interval: ExpenseRecurrenceInterval,
     *     frequency: int,
     *     dayOfWeek: ?int,
     *     dayOfMonth: ?int,
     *     month: ?int,
     *     startDate: string,
     *     endDate: string
     * }
     */
    public static function parseTransactionInput(array $input): array
    {
        $type = self::parseTransactionType($input['type'] ?? null);
        $amountCents = self::parseAmountCents($input['amountCents'] ?? null);
        $interval = self::parseInterval($input['interval'] ?? null);
        $frequency = self::parseFrequency($input['frequency'] ?? null);
        $startDate = self::parseDateInput($input['startDate'] ?? null, 'startDate');
        $endDate = self::parseDateInput($input['endDate'] ?? null, 'endDate');
        self::assertDateOrder($startDate, $endDate);
        [$dayOfWeek, $dayOfMonth, $month] = self::normalizeRecurrence(
            $interval,
            $frequency,
            $input['dayOfWeek'] ?? null,
            $input['dayOfMonth'] ?? null,
            $input['month'] ?? null,
        );

        return [
            'type' => $type,
            'amountCents' => $amountCents,
            'interval' => $interval,
            'frequency' => $frequency,
            'dayOfWeek' => $dayOfWeek,
            'dayOfMonth' => $dayOfMonth,
            'month' => $month,
            'startDate' => $startDate,
            'endDate' => $endDate,
        ];
    }

    public static function tryParseInterval(mixed $value): ?ExpenseRecurrenceInterval
    {
        if ($value instanceof ExpenseRecurrenceInterval) {
            return $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $interval = EnumValue::tryParse(ExpenseRecurrenceInterval::class, $value);
        return $interval instanceof ExpenseRecurrenceInterval ? $interval : null;
    }

    public static function recurrenceFieldsMatch(
        ExpenseRecurrenceInterval $interval,
        mixed $dayOfWeek,
        mixed $dayOfMonth,
        mixed $month,
    ): bool {
        $shape = self::recurrenceShape($interval);
        $values = [
            'dayOfWeek' => $dayOfWeek,
            'dayOfMonth' => $dayOfMonth,
            'month' => $month,
        ];
        foreach ($shape['forbidden'] as $field) {
            if ($values[$field] !== null) {
                return false;
            }
        }
        foreach ($shape['required'] as $field) {
            if ($values[$field] === null) {
                return false;
            }
        }
        return true;
    }

    public static function onceFrequencyMatches(mixed $frequency): bool
    {
        return $frequency === null || $frequency === self::DEFAULT_FREQUENCY;
    }

    public static function isValidAnnualDay(mixed $dayOfMonth, mixed $month): bool
    {
        if (!is_int($dayOfMonth) || !is_int($month)) {
            return true;
        }
        if ($month < ExpenseCalculatorLimits::MIN_MONTH || $month > ExpenseCalculatorLimits::MAX_MONTH) {
            return true;
        }
        if ($dayOfMonth < ExpenseCalculatorLimits::MIN_DAY_OF_MONTH) {
            return false;
        }
        return $dayOfMonth <= self::daysInMonth(self::LEAP_REFERENCE_YEAR, $month);
    }

    public static function parseStoredDate(string $value): DateTimeImmutable
    {
        return CalendarDate::tryParse($value)
            ?? throw new InvalidArgumentException("Invalid date '$value'; expected a valid YYYY-MM-DD date.");
    }

    /**
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
     */
    public static function parseStoredDateRange(string $startDate, string $endDate): array
    {
        $start = self::parseStoredDate($startDate);
        $end = self::parseStoredDate($endDate);
        self::assertDateOrder($startDate, $endDate);
        return [$start, $end];
    }

    public static function assertValidStoredRecurrence(
        ExpenseRecurrenceInterval $interval,
        int $frequency,
        ?int $dayOfWeek,
        ?int $dayOfMonth,
        ?int $month,
    ): void {
        if ($frequency < ExpenseCalculatorLimits::MIN_FREQUENCY) {
            throw new InvalidArgumentException('Recurrence frequency must be at least 1.');
        }
        if ($frequency > ExpenseCalculatorLimits::MAX_FREQUENCY) {
            throw new InvalidArgumentException(sprintf(
                'Recurrence frequency must be at most %d.',
                ExpenseCalculatorLimits::MAX_FREQUENCY,
            ));
        }

        $shape = self::recurrenceShape($interval);
        if ($shape['frequencyMustBeOne'] && $frequency !== self::DEFAULT_FREQUENCY) {
            throw new InvalidArgumentException('A one-time transaction must have frequency 1.');
        }
        $values = [
            'dayOfWeek' => $dayOfWeek,
            'dayOfMonth' => $dayOfMonth,
            'month' => $month,
        ];
        foreach ($shape['forbidden'] as $field) {
            self::assertNullRecurrenceField($values[$field], $field, $interval->value);
        }
        foreach ($shape['required'] as $field) {
            if ($field === 'month') {
                if ($values['month'] === null
                    || $values['month'] < ExpenseCalculatorLimits::MIN_MONTH
                    || $values['month'] > ExpenseCalculatorLimits::MAX_MONTH) {
                    throw new InvalidArgumentException(sprintf(
                        'The month must be between %d and %d.',
                        ExpenseCalculatorLimits::MIN_MONTH,
                        ExpenseCalculatorLimits::MAX_MONTH,
                    ));
                }
                continue;
            }
            if ($field === 'dayOfMonth') {
                $maximumDay = $shape['dayOfMonthUsesMonth']
                    ? self::daysInMonth(self::LEAP_REFERENCE_YEAR, $values['month'])
                    : ExpenseCalculatorLimits::MAX_DAY_OF_MONTH;
                if ($values['dayOfMonth'] === null
                    || $values['dayOfMonth'] < ExpenseCalculatorLimits::MIN_DAY_OF_MONTH
                    || $values['dayOfMonth'] > $maximumDay) {
                    throw new InvalidArgumentException(sprintf(
                        'The day of month must be between %d and %d.',
                        ExpenseCalculatorLimits::MIN_DAY_OF_MONTH,
                        $maximumDay,
                    ));
                }
                continue;
            }
            if ($values['dayOfWeek'] === null
                || $values['dayOfWeek'] < ExpenseCalculatorLimits::MIN_DAY_OF_WEEK
                || $values['dayOfWeek'] > ExpenseCalculatorLimits::MAX_DAY_OF_WEEK) {
                throw new InvalidArgumentException(sprintf(
                    'The day of week must be between %d and %d.',
                    ExpenseCalculatorLimits::MIN_DAY_OF_WEEK,
                    ExpenseCalculatorLimits::MAX_DAY_OF_WEEK,
                ));
            }
        }
    }

    public static function tryParseSummaryView(mixed $value): ?ExpenseSummaryView
    {
        if ($value instanceof ExpenseSummaryView) {
            return $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $view = EnumValue::tryParse(ExpenseSummaryView::class, $value);
        return $view instanceof ExpenseSummaryView ? $view : null;
    }

    public static function summaryPeriodMatches(ExpenseSummaryView $view, mixed $month, mixed $week): bool
    {
        return match ($view) {
            ExpenseSummaryView::MONTHLY => $month !== null && $week === null,
            ExpenseSummaryView::WEEKLY => $week !== null && $month === null,
            ExpenseSummaryView::ANNUAL => $month === null && $week === null,
        };
    }

    /**
     * @return array{view: ExpenseSummaryView, year: int, month: ?int, week: ?int}
     */
    public static function parseSummaryPeriod(
        string $view,
        int $year,
        ?int $month = null,
        ?int $week = null,
    ): array {
        self::assertValidYear($year);
        $parsedView = self::tryParseSummaryView($view)
            ?? throw new InvalidArgumentException("Unsupported expense summary view '$view'.");

        return match ($parsedView) {
            ExpenseSummaryView::WEEKLY => self::parseWeeklyPeriod($year, $month, $week),
            ExpenseSummaryView::MONTHLY => self::parseMonthlyPeriod($year, $month, $week),
            ExpenseSummaryView::ANNUAL => self::parseAnnualPeriod($year, $month, $week),
        };
    }

    public static function tryParseIntegerValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '' || !ctype_digit($value)) {
            return null;
        }
        $digits = ltrim($value, '0');
        if ($digits === '') {
            return 0;
        }
        $maximum = (string)PHP_INT_MAX;
        $comparison = strlen($digits) <=> strlen($maximum);
        if ($comparison > 0 || ($comparison === 0 && strcmp($digits, $maximum) > 0)) {
            return null;
        }
        return (int)$digits;
    }

    public static function isValidYear(int $year): bool
    {
        return $year >= ExpenseCalculatorLimits::MIN_YEAR && $year <= ExpenseCalculatorLimits::MAX_YEAR;
    }

    public static function isoWeekExistsInYear(int $isoYear, int $weekNumber): bool
    {
        return self::isValidYear($isoYear)
            && $weekNumber >= ExpenseCalculatorLimits::MIN_WEEK
            && $weekNumber <= ExpenseCalculatorLimits::MAX_WEEK
            && $weekNumber <= self::isoWeeksInYear($isoYear);
    }

    public static function daysInMonth(int $year, int $month): int
    {
        self::assertValidYear($year);
        self::assertValidMonth($month);
        return (int) self::parseStoredDate(sprintf('%04d-%02d-01', $year, $month))->format('t');
    }

    public static function isoWeeksInYear(int $isoYear): int
    {
        self::assertValidYear($isoYear);
        return (int) self::parseStoredDate(sprintf('%04d-12-28', $isoYear))->format('W');
    }

    /**
     * @return array{startDate: string, endDate: string}
     */
    public static function isoWeekBounds(int $isoYear, int $weekNumber): array
    {
        self::assertValidYear($isoYear);
        if ($weekNumber < ExpenseCalculatorLimits::MIN_WEEK || $weekNumber > self::isoWeeksInYear($isoYear)) {
            throw new InvalidArgumentException(
                "ISO week $weekNumber does not exist in ISO year $isoYear."
            );
        }

        $start = self::parseStoredDate(sprintf('%04d-01-04', $isoYear))
            ->setISODate($isoYear, $weekNumber, 1);
        return [
            'startDate' => CalendarDate::format($start),
            'endDate' => CalendarDate::format($start->modify('+6 days')),
        ];
    }

    /**
     * @return array{startDate: string, endDate: string}
     */
    public static function monthBounds(int $year, int $month): array
    {
        self::assertValidYear($year);
        self::assertValidMonth($month);
        return [
            'startDate' => sprintf('%04d-%02d-01', $year, $month),
            'endDate' => sprintf('%04d-%02d-%02d', $year, $month, self::daysInMonth($year, $month)),
        ];
    }

    private static function parseTransactionType(mixed $value): ExpenseTransactionType
    {
        if ($value === null) {
            return ExpenseTransactionType::EXPENSE;
        }
        if ($value instanceof ExpenseTransactionType) {
            return $value;
        }
        if (is_string($value)) {
            $type = EnumValue::tryParse(ExpenseTransactionType::class, $value);
            if ($type instanceof ExpenseTransactionType) {
                return $type;
            }
            throw new InvalidArgumentException("Unsupported transaction type '$value'.");
        }
        throw new InvalidArgumentException('The type must be expense or income.');
    }

    private static function parseAmountCents(mixed $value): int
    {
        if (!is_int($value)
            || $value < ExpenseCalculatorLimits::MIN_AMOUNT_CENTS
            || $value > ExpenseCalculatorLimits::MAX_AMOUNT_CENTS) {
            throw new InvalidArgumentException(sprintf(
                'The amountCents must be an integer between %d and %d.',
                ExpenseCalculatorLimits::MIN_AMOUNT_CENTS,
                ExpenseCalculatorLimits::MAX_AMOUNT_CENTS,
            ));
        }

        return $value;
    }

    private static function parseInterval(mixed $value): ExpenseRecurrenceInterval
    {
        if ($value instanceof ExpenseRecurrenceInterval) {
            return $value;
        }
        if (is_string($value)) {
            $interval = self::tryParseInterval($value);
            if ($interval !== null) {
                return $interval;
            }
            throw new InvalidArgumentException("Unsupported recurrence interval '$value'.");
        }
        throw new InvalidArgumentException('A valid recurrence interval is required.');
    }

    private static function parseFrequency(mixed $value): int
    {
        if ($value === null) {
            return self::DEFAULT_FREQUENCY;
        }
        if (!is_int($value)
            || $value < ExpenseCalculatorLimits::MIN_FREQUENCY
            || $value > ExpenseCalculatorLimits::MAX_FREQUENCY) {
            throw new InvalidArgumentException(sprintf(
                'The frequency must be an integer between %d and %d.',
                ExpenseCalculatorLimits::MIN_FREQUENCY,
                ExpenseCalculatorLimits::MAX_FREQUENCY,
            ));
        }

        return $value;
    }

    private static function parseDateInput(mixed $value, string $name): string
    {
        $date = is_string($value) ? CalendarDate::tryParse($value) : null;
        if ($date === null) {
            throw new InvalidArgumentException("The $name must be a valid YYYY-MM-DD date.");
        }

        return CalendarDate::format($date);
    }

    private static function assertDateOrder(string $startDate, string $endDate): void
    {
        if ($endDate < $startDate) {
            throw new InvalidArgumentException('The end date must not be before the start date.');
        }
    }

    /**
     * @return array{
     *     frequencyMustBeOne: bool,
     *     forbidden: list<'dayOfWeek'|'dayOfMonth'|'month'>,
     *     required: list<'dayOfWeek'|'dayOfMonth'|'month'>,
     *     dayOfMonthUsesMonth: bool
     * }
     */
    private static function recurrenceShape(ExpenseRecurrenceInterval $interval): array
    {
        return match ($interval) {
            ExpenseRecurrenceInterval::ONCE => [
                'frequencyMustBeOne' => true,
                'forbidden' => ['dayOfWeek', 'dayOfMonth', 'month'],
                'required' => [],
                'dayOfMonthUsesMonth' => false,
            ],
            ExpenseRecurrenceInterval::WEEKLY => [
                'frequencyMustBeOne' => false,
                'forbidden' => ['dayOfMonth', 'month'],
                'required' => ['dayOfWeek'],
                'dayOfMonthUsesMonth' => false,
            ],
            ExpenseRecurrenceInterval::MONTHLY => [
                'frequencyMustBeOne' => false,
                'forbidden' => ['dayOfWeek', 'month'],
                'required' => ['dayOfMonth'],
                'dayOfMonthUsesMonth' => false,
            ],
            ExpenseRecurrenceInterval::ANNUALLY => [
                'frequencyMustBeOne' => false,
                'forbidden' => ['dayOfWeek'],
                'required' => ['month', 'dayOfMonth'],
                'dayOfMonthUsesMonth' => true,
            ],
        };
    }

    /**
     * @return array{0: ?int, 1: ?int, 2: ?int}
     */
    private static function normalizeRecurrence(
        ExpenseRecurrenceInterval $interval,
        int $frequency,
        mixed $dayOfWeek,
        mixed $dayOfMonth,
        mixed $month,
    ): array {
        $shape = self::recurrenceShape($interval);
        if ($shape['frequencyMustBeOne'] && $frequency !== self::DEFAULT_FREQUENCY) {
            throw new InvalidArgumentException('A one-time transaction must have frequency 1.');
        }
        $values = [
            'dayOfWeek' => $dayOfWeek,
            'dayOfMonth' => $dayOfMonth,
            'month' => $month,
        ];
        foreach ($shape['forbidden'] as $field) {
            self::assertNullRecurrenceField($values[$field], $field, $interval->value);
        }

        $normalized = [
            'dayOfWeek' => null,
            'dayOfMonth' => null,
            'month' => null,
        ];
        foreach ($shape['required'] as $field) {
            if ($field === 'month') {
                $normalized['month'] = self::requireIntInRange(
                    $values['month'],
                    ExpenseCalculatorLimits::MIN_MONTH,
                    ExpenseCalculatorLimits::MAX_MONTH,
                    'month',
                );
                continue;
            }
            if ($field === 'dayOfMonth') {
                $maximumDay = $shape['dayOfMonthUsesMonth']
                    ? self::daysInMonth(self::LEAP_REFERENCE_YEAR, $normalized['month'])
                    : ExpenseCalculatorLimits::MAX_DAY_OF_MONTH;
                $normalized['dayOfMonth'] = self::requireIntInRange(
                    $values['dayOfMonth'],
                    ExpenseCalculatorLimits::MIN_DAY_OF_MONTH,
                    $maximumDay,
                    'dayOfMonth',
                );
                continue;
            }
            $normalized['dayOfWeek'] = self::requireIntInRange(
                $values['dayOfWeek'],
                ExpenseCalculatorLimits::MIN_DAY_OF_WEEK,
                ExpenseCalculatorLimits::MAX_DAY_OF_WEEK,
                'dayOfWeek',
            );
        }
        return [
            $normalized['dayOfWeek'],
            $normalized['dayOfMonth'],
            $normalized['month'],
        ];
    }

    private static function assertNullRecurrenceField(mixed $value, string $name, string $interval): void
    {
        if ($value !== null) {
            throw new InvalidArgumentException("The $name must be null for a $interval transaction.");
        }
    }

    private static function requireIntInRange(mixed $value, int $min, int $max, string $name): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("The $name must be an integer between $min and $max.");
        }

        return $value;
    }

    private static function parseWeeklyPeriod(int $year, ?int $month, ?int $week): array
    {
        if ($week === null) {
            throw new InvalidArgumentException('A week number is required for a weekly summary.');
        }
        if ($month !== null) {
            throw new InvalidArgumentException('Summary period parameters must match the selected view.');
        }
        if ($week < ExpenseCalculatorLimits::MIN_WEEK || $week > self::isoWeeksInYear($year)) {
            throw new InvalidArgumentException(
                "ISO week $week does not exist in ISO year $year."
            );
        }
        return [
            'view' => ExpenseSummaryView::WEEKLY,
            'year' => $year,
            'month' => null,
            'week' => $week,
        ];
    }

    private static function parseMonthlyPeriod(int $year, ?int $month, ?int $week): array
    {
        if ($month === null) {
            throw new InvalidArgumentException('A month is required for a monthly summary.');
        }
        if ($week !== null) {
            throw new InvalidArgumentException('Summary period parameters must match the selected view.');
        }
        self::assertValidMonth($month);
        return [
            'view' => ExpenseSummaryView::MONTHLY,
            'year' => $year,
            'month' => $month,
            'week' => null,
        ];
    }

    private static function parseAnnualPeriod(int $year, ?int $month, ?int $week): array
    {
        if ($month !== null || $week !== null) {
            throw new InvalidArgumentException('Summary period parameters must match the selected view.');
        }
        return [
            'view' => ExpenseSummaryView::ANNUAL,
            'year' => $year,
            'month' => null,
            'week' => null,
        ];
    }

    private static function assertValidYear(int $year): void
    {
        if (!self::isValidYear($year)) {
            throw new InvalidArgumentException(sprintf(
                'The year must be between %d and %d.',
                ExpenseCalculatorLimits::MIN_YEAR,
                ExpenseCalculatorLimits::MAX_YEAR,
            ));
        }
    }

    private static function assertValidMonth(int $month): void
    {
        if ($month < ExpenseCalculatorLimits::MIN_MONTH || $month > ExpenseCalculatorLimits::MAX_MONTH) {
            throw new InvalidArgumentException(sprintf(
                'The month must be between %d and %d.',
                ExpenseCalculatorLimits::MIN_MONTH,
                ExpenseCalculatorLimits::MAX_MONTH,
            ));
        }
    }
}

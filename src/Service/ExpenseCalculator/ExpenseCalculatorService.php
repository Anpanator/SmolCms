<?php

declare(strict_types=1);

namespace SmolCms\Service\ExpenseCalculator;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\ExpenseCurrency;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Data\Constant\ExpenseTransactionType;
use SmolCms\Data\Persistence\ExpenseCalculationEntity;
use SmolCms\Data\Persistence\ExpenseTransactionEntity;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\DB\ExpenseCalculationEntityService;
use SmolCms\Service\DB\ExpenseTransactionEntityService;

/**
 * Private expense calculations, their transactions, and on-demand period
 * summaries. Every lookup is scoped to the owning actor; missing, malformed, or
 * foreign rows are reported as not found.
 */
readonly class ExpenseCalculatorService
{
    public function __construct(
        private ExpenseCalculationEntityService $calculationEntityService,
        private ExpenseTransactionEntityService $transactionEntityService,
        private ExpenseRecurrenceService        $recurrenceService,
        private Clock                           $clock,
    ) {
    }

    /**
     * @return list<array{
     *     id: int,
     *     title: string,
     *     currency: string,
     *     created: string
     * }>
     */
    public function listCalculations(int $actorId): array
    {
        return array_map(
            self::calculationPayload(...),
            $this->calculationEntityService->findByOwnerId($actorId),
        );
    }

    /**
     * @return array{
     *     id: int,
     *     title: string,
     *     currency: string,
     *     created: string
     * }
     */
    public function createCalculation(
        int $actorId,
        string $title,
        string|ExpenseCurrency $currency = 'EUR',
    ): array {
        $normalizedTitle = self::normalizeTitle($title);
        $supportedCurrency = self::normalizeCurrency($currency);
        $calculation = new ExpenseCalculationEntity(
            id: null,
            ownerId: $actorId,
            title: $normalizedTitle,
            currency: $supportedCurrency,
            created: $this->clock->now(),
        );
        $this->calculationEntityService->saveAsNew($calculation);

        return self::calculationPayload($calculation);
    }

    /**
     * @return array{
     *     calculation: array{id: int, title: string, currency: string, created: string},
     *     transactions: list<array{
     *         id: int,
     *         calculationId: int,
     *         type: string,
     *         amountCents: int,
     *         interval: string,
     *         frequency: int,
     *         dayOfWeek: ?int,
     *         dayOfMonth: ?int,
     *         month: ?int,
     *         startDate: string,
     *         endDate: string,
     *         created: string,
     *         updated: string
     *     }>
     * }|null
     */
    public function getCalculation(int $actorId, int $calculationId): ?array
    {
        $calculation = $this->findOwnedCalculation($actorId, $calculationId);
        if ($calculation === null) {
            return null;
        }

        $transactions = array_map(
            self::transactionPayload(...),
            $this->transactionEntityService->findByCalculationId($calculationId),
        );

        return [
            'calculation' => self::calculationPayload($calculation),
            'transactions' => $transactions,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{
     *     id: int,
     *     calculationId: int,
     *     type: string,
     *     amountCents: int,
     *     interval: string,
     *     frequency: int,
     *     dayOfWeek: ?int,
     *     dayOfMonth: ?int,
     *     month: ?int,
     *     startDate: string,
     *     endDate: string,
     *     created: string,
     *     updated: string
     * }|null
     */
    public function createTransaction(int $actorId, int $calculationId, array $input): ?array
    {
        $calculation = $this->findOwnedCalculation($actorId, $calculationId);
        if ($calculation === null) {
            return null;
        }

        $validated = self::validateTransactionInput($input);
        $now = $this->clock->now();
        $transaction = new ExpenseTransactionEntity(
            id: null,
            calculationId: $calculationId,
            type: $validated['type'],
            amountCents: $validated['amountCents'],
            interval: $validated['interval'],
            frequency: $validated['frequency'],
            dayOfWeek: $validated['dayOfWeek'],
            dayOfMonth: $validated['dayOfMonth'],
            month: $validated['month'],
            startDate: $validated['startDate'],
            endDate: $validated['endDate'],
            created: $now,
            updated: $now,
        );
        $this->transactionEntityService->saveAsNew($transaction);

        return self::transactionPayload($transaction);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{
     *     id: int,
     *     calculationId: int,
     *     type: string,
     *     amountCents: int,
     *     interval: string,
     *     frequency: int,
     *     dayOfWeek: ?int,
     *     dayOfMonth: ?int,
     *     month: ?int,
     *     startDate: string,
     *     endDate: string,
     *     created: string,
     *     updated: string
     * }|null
     */
    public function updateTransaction(
        int $actorId,
        int $calculationId,
        int $transactionId,
        array $input,
    ): ?array {
        $calculation = $this->findOwnedCalculation($actorId, $calculationId);
        if ($calculation === null) {
            return null;
        }
        $transaction = $this->findTransactionForCalculation($calculationId, $transactionId);
        if ($transaction === null) {
            return null;
        }

        $validated = self::validateTransactionInput($input);
        $transaction->setType($validated['type']);
        $transaction->setAmountCents($validated['amountCents']);
        $transaction->setInterval($validated['interval']);
        $transaction->setFrequency($validated['frequency']);
        $transaction->setDayOfWeek($validated['dayOfWeek']);
        $transaction->setDayOfMonth($validated['dayOfMonth']);
        $transaction->setMonth($validated['month']);
        $transaction->setStartDate($validated['startDate']);
        $transaction->setEndDate($validated['endDate']);
        $transaction->setUpdated($this->clock->now());
        $this->transactionEntityService->update($transaction);

        return self::transactionPayload($transaction);
    }

    public function deleteTransaction(int $actorId, int $calculationId, int $transactionId): bool
    {
        $calculation = $this->findOwnedCalculation($actorId, $calculationId);
        if ($calculation === null) {
            return false;
        }
        $transaction = $this->findTransactionForCalculation($calculationId, $transactionId);
        if ($transaction === null) {
            return false;
        }

        return $this->transactionEntityService->deleteById(self::requireId($transaction->getId()));
    }

    /**
     * @return array{
     *     view: string,
     *     periods: list<array<string, mixed>>,
     *     total: array{incomeCents: int, expenseCents: int, netCents: int}
     * }|null
     */
    public function getSummary(
        int $actorId,
        int $calculationId,
        string $view,
        int $year,
        ?int $month = null,
        ?int $week = null,
    ): ?array {
        $calculation = $this->findOwnedCalculation($actorId, $calculationId);
        if ($calculation === null) {
            return null;
        }
        $transactions = $this->transactionEntityService->findByCalculationId($calculationId);

        return $this->recurrenceService->summarize($transactions, $view, $year, $month, $week);
    }

    private function findOwnedCalculation(int $actorId, int $calculationId): ?ExpenseCalculationEntity
    {
        if ($calculationId <= 0) {
            return null;
        }
        $calculation = $this->calculationEntityService->findOneById($calculationId);
        if ($calculation === null || $calculation->getOwnerId() !== $actorId) {
            return null;
        }

        return $calculation;
    }

    private function findTransactionForCalculation(
        int $calculationId,
        int $transactionId,
    ): ?ExpenseTransactionEntity {
        if ($transactionId <= 0) {
            return null;
        }
        $transaction = $this->transactionEntityService->findOneById($transactionId);
        if ($transaction === null || $transaction->getCalculationId() !== $calculationId) {
            return null;
        }

        return $transaction;
    }

    private static function normalizeTitle(string $title): string
    {
        if (!mb_check_encoding($title, 'UTF-8')) {
            throw new InvalidArgumentException('The title must be valid UTF-8.');
        }
        $normalized = mb_trim($title);
        $length = mb_strlen($normalized, 'UTF-8');
        if ($length < ExpenseCalculatorLimits::MIN_TITLE_LENGTH
            || $length > ExpenseCalculatorLimits::MAX_TITLE_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'The title must contain between %d and %d characters.',
                ExpenseCalculatorLimits::MIN_TITLE_LENGTH,
                ExpenseCalculatorLimits::MAX_TITLE_LENGTH,
            ));
        }

        return $normalized;
    }

    private static function normalizeCurrency(string|ExpenseCurrency $currency): ExpenseCurrency
    {
        if ($currency === ExpenseCurrency::EUR || $currency === ExpenseCurrency::EUR->value) {
            return ExpenseCurrency::EUR;
        }
        $value = $currency instanceof ExpenseCurrency ? $currency->value : $currency;
        throw new InvalidArgumentException("Unsupported currency '$value'; only EUR is supported.");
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
    private static function validateTransactionInput(array $input): array
    {
        $type = self::parseTransactionType($input['type'] ?? null);
        $amountCents = self::parseAmountCents($input['amountCents'] ?? null);
        $interval = self::parseInterval($input['interval'] ?? null);
        $frequency = self::parseFrequency($input['frequency'] ?? null);
        $startDate = self::parseDateInput($input['startDate'] ?? null, 'startDate');
        $endDate = self::parseDateInput($input['endDate'] ?? null, 'endDate');
        if ($endDate < $startDate) {
            throw new InvalidArgumentException('The end date must not be before the start date.');
        }

        $rawDayOfWeek = $input['dayOfWeek'] ?? null;
        $rawDayOfMonth = $input['dayOfMonth'] ?? null;
        $rawMonth = $input['month'] ?? null;
        [$dayOfWeek, $dayOfMonth, $month] = match ($interval) {
            ExpenseRecurrenceInterval::ONCE => self::onceRecurrence($frequency, $rawDayOfWeek, $rawDayOfMonth, $rawMonth),
            ExpenseRecurrenceInterval::WEEKLY => self::weeklyRecurrence($rawDayOfWeek, $rawDayOfMonth, $rawMonth),
            ExpenseRecurrenceInterval::MONTHLY => self::monthlyRecurrence($rawDayOfWeek, $rawDayOfMonth, $rawMonth),
            ExpenseRecurrenceInterval::ANNUALLY => self::annualRecurrence($rawDayOfWeek, $rawDayOfMonth, $rawMonth),
        };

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

    private static function parseTransactionType(mixed $value): ExpenseTransactionType
    {
        if ($value === null) {
            return ExpenseTransactionType::EXPENSE;
        }
        if ($value instanceof ExpenseTransactionType) {
            return $value;
        }
        if (is_string($value)) {
            return ExpenseTransactionType::tryFrom($value)
                ?? throw new InvalidArgumentException("Unsupported transaction type '$value'.");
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
            return ExpenseRecurrenceInterval::tryFrom($value)
                ?? throw new InvalidArgumentException("Unsupported recurrence interval '$value'.");
        }
        throw new InvalidArgumentException('A valid recurrence interval is required.');
    }

    private static function parseFrequency(mixed $value): int
    {
        if ($value === null) {
            return 1;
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
        if (!is_string($value)
            || preg_match(ExpenseCalculatorLimits::DATE_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException("The $name must be a valid YYYY-MM-DD date.");
        }
        $date = DateTimeImmutable::createFromFormat(
            '!' . ExpenseCalculatorLimits::DATE_FORMAT,
            $value,
            new DateTimeZone('UTC'),
        );
        if ($date === false || $date->format(ExpenseCalculatorLimits::DATE_FORMAT) !== $value) {
            throw new InvalidArgumentException("The $name must be a valid YYYY-MM-DD date.");
        }

        return $value;
    }

    /**
     * @return array{0: null, 1: null, 2: null}
     */
    private static function onceRecurrence(
        int $frequency,
        mixed $dayOfWeek,
        mixed $dayOfMonth,
        mixed $month,
    ): array {
        if ($frequency !== 1) {
            throw new InvalidArgumentException('A one-time transaction must have frequency 1.');
        }
        self::assertNullRecurrenceField($dayOfWeek, 'dayOfWeek', 'once');
        self::assertNullRecurrenceField($dayOfMonth, 'dayOfMonth', 'once');
        self::assertNullRecurrenceField($month, 'month', 'once');
        return [null, null, null];
    }

    /**
     * @return array{0: int, 1: null, 2: null}
     */
    private static function weeklyRecurrence(mixed $dayOfWeek, mixed $dayOfMonth, mixed $month): array
    {
        self::assertNullRecurrenceField($dayOfMonth, 'dayOfMonth', 'weekly');
        self::assertNullRecurrenceField($month, 'month', 'weekly');
        return [
            self::requireIntInRange(
                $dayOfWeek,
                ExpenseCalculatorLimits::MIN_DAY_OF_WEEK,
                ExpenseCalculatorLimits::MAX_DAY_OF_WEEK,
                'dayOfWeek',
            ),
            null,
            null,
        ];
    }

    /**
     * @return array{0: null, 1: int, 2: null}
     */
    private static function monthlyRecurrence(mixed $dayOfWeek, mixed $dayOfMonth, mixed $month): array
    {
        self::assertNullRecurrenceField($dayOfWeek, 'dayOfWeek', 'monthly');
        self::assertNullRecurrenceField($month, 'month', 'monthly');
        return [
            null,
            self::requireIntInRange(
                $dayOfMonth,
                ExpenseCalculatorLimits::MIN_DAY_OF_MONTH,
                ExpenseCalculatorLimits::MAX_DAY_OF_MONTH,
                'dayOfMonth',
            ),
            null,
        ];
    }

    /**
     * @return array{0: null, 1: int, 2: int}
     */
    private static function annualRecurrence(mixed $dayOfWeek, mixed $dayOfMonth, mixed $month): array
    {
        self::assertNullRecurrenceField($dayOfWeek, 'dayOfWeek', 'annually');
        $normalizedMonth = self::requireIntInRange(
            $month,
            ExpenseCalculatorLimits::MIN_MONTH,
            ExpenseCalculatorLimits::MAX_MONTH,
            'month',
        );
        $maximumDay = ExpenseRecurrenceService::daysInMonth(2024, $normalizedMonth);
        $normalizedDay = self::requireIntInRange(
            $dayOfMonth,
            ExpenseCalculatorLimits::MIN_DAY_OF_MONTH,
            $maximumDay,
            'dayOfMonth',
        );

        return [null, $normalizedDay, $normalizedMonth];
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

    /**
     * @return array{id: int, title: string, currency: string, created: string}
     */
    private static function calculationPayload(ExpenseCalculationEntity $calculation): array
    {
        return [
            'id' => self::requireId($calculation->getId()),
            'title' => $calculation->getTitle(),
            'currency' => $calculation->getCurrency()->value,
            'created' => $calculation->getCreated()->format(DateTimeFormat::SQL),
        ];
    }

    /**
     * @return array{
     *     id: int,
     *     calculationId: int,
     *     type: string,
     *     amountCents: int,
     *     interval: string,
     *     frequency: int,
     *     dayOfWeek: ?int,
     *     dayOfMonth: ?int,
     *     month: ?int,
     *     startDate: string,
     *     endDate: string,
     *     created: string,
     *     updated: string
     * }
     */
    private static function transactionPayload(ExpenseTransactionEntity $transaction): array
    {
        return [
            'id' => self::requireId($transaction->getId()),
            'calculationId' => $transaction->getCalculationId(),
            'type' => $transaction->getType()->value,
            'amountCents' => $transaction->getAmountCents(),
            'interval' => $transaction->getInterval()->value,
            'frequency' => $transaction->getFrequency(),
            'dayOfWeek' => $transaction->getDayOfWeek(),
            'dayOfMonth' => $transaction->getDayOfMonth(),
            'month' => $transaction->getMonth(),
            'startDate' => $transaction->getStartDate(),
            'endDate' => $transaction->getEndDate(),
            'created' => $transaction->getCreated()->format(DateTimeFormat::SQL),
            'updated' => $transaction->getUpdated()->format(DateTimeFormat::SQL),
        ];
    }

    private static function requireId(?int $id): int
    {
        return $id ?? throw new InvalidStateException('Expected a persisted expense calculator entity ID.');
    }
}

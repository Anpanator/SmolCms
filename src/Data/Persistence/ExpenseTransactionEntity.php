<?php

declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use DateTime;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Data\Constant\ExpenseTransactionType;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'expense_transaction')]
class ExpenseTransactionEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $calculationId,
        private ExpenseTransactionType $type,
        private int $amountCents,
        private ExpenseRecurrenceInterval $interval,
        private int $frequency,
        private ?int $dayOfWeek,
        private ?int $dayOfMonth,
        private ?int $month,
        private string $startDate,
        private string $endDate,
        private DateTime $created,
        private DateTime $updated,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getCalculationId(): int
    {
        return $this->calculationId;
    }

    public function setCalculationId(int $calculationId): void
    {
        $this->calculationId = $calculationId;
    }

    public function getType(): ExpenseTransactionType
    {
        return $this->type;
    }

    public function setType(ExpenseTransactionType $type): void
    {
        $this->type = $type;
    }

    public function getAmountCents(): int
    {
        return $this->amountCents;
    }

    public function setAmountCents(int $amountCents): void
    {
        $this->amountCents = $amountCents;
    }

    public function getInterval(): ExpenseRecurrenceInterval
    {
        return $this->interval;
    }

    public function setInterval(ExpenseRecurrenceInterval $interval): void
    {
        $this->interval = $interval;
    }

    public function getFrequency(): int
    {
        return $this->frequency;
    }

    public function setFrequency(int $frequency): void
    {
        $this->frequency = $frequency;
    }

    public function getDayOfWeek(): ?int
    {
        return $this->dayOfWeek;
    }

    public function setDayOfWeek(?int $dayOfWeek): void
    {
        $this->dayOfWeek = $dayOfWeek;
    }

    public function getDayOfMonth(): ?int
    {
        return $this->dayOfMonth;
    }

    public function setDayOfMonth(?int $dayOfMonth): void
    {
        $this->dayOfMonth = $dayOfMonth;
    }

    public function getMonth(): ?int
    {
        return $this->month;
    }

    public function setMonth(?int $month): void
    {
        $this->month = $month;
    }

    public function getStartDate(): string
    {
        return $this->startDate;
    }

    public function setStartDate(string $startDate): void
    {
        $this->startDate = $startDate;
    }

    public function getEndDate(): string
    {
        return $this->endDate;
    }

    public function setEndDate(string $endDate): void
    {
        $this->endDate = $endDate;
    }

    public function getCreated(): DateTime
    {
        return $this->created;
    }

    public function getUpdated(): DateTime
    {
        return $this->updated;
    }

    public function setUpdated(DateTime $updated): void
    {
        $this->updated = $updated;
    }
}

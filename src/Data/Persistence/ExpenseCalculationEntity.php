<?php

declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use DateTime;
use SmolCms\Data\Constant\ExpenseCurrency;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'expense_calculation')]
class ExpenseCalculationEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $ownerId,
        private string $title,
        private ExpenseCurrency $currency,
        private DateTime $created,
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

    public function getOwnerId(): int
    {
        return $this->ownerId;
    }

    public function setOwnerId(int $ownerId): void
    {
        $this->ownerId = $ownerId;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function getCurrency(): ExpenseCurrency
    {
        return $this->currency;
    }

    public function setCurrency(ExpenseCurrency $currency): void
    {
        $this->currency = $currency;
    }

    public function getCreated(): DateTime
    {
        return $this->created;
    }
}

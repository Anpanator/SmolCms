<?php

declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use DateTime;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'rate_limit')]
class RateLimitEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private string $rateKey,
        private DateTime $windowStarted,
        private int $counter,
        private ?DateTime $blockedUntil,
    )
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getRateKey(): string
    {
        return $this->rateKey;
    }

    public function setRateKey(string $rateKey): void
    {
        $this->rateKey = $rateKey;
    }

    public function getWindowStarted(): DateTime
    {
        return $this->windowStarted;
    }

    public function setWindowStarted(DateTime $windowStarted): void
    {
        $this->windowStarted = $windowStarted;
    }

    public function getCounter(): int
    {
        return $this->counter;
    }

    public function setCounter(int $counter): void
    {
        $this->counter = $counter;
    }

    public function getBlockedUntil(): ?DateTime
    {
        return $this->blockedUntil;
    }

    public function setBlockedUntil(?DateTime $blockedUntil): void
    {
        $this->blockedUntil = $blockedUntil;
    }
}

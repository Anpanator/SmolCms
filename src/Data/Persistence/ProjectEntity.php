<?php
declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use DateTime;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'project')]
class ProjectEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private string $name,
        private string $slug,
        private string $taskShort,
        private int $ownerId,
        private int $nextTaskNumber,
        private DateTime $created,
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

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getTaskShort(): string
    {
        return $this->taskShort;
    }

    public function getOwnerId(): int
    {
        return $this->ownerId;
    }

    public function setOwnerId(int $ownerId): void
    {
        $this->ownerId = $ownerId;
    }

    public function getNextTaskNumber(): int
    {
        return $this->nextTaskNumber;
    }

    public function setNextTaskNumber(int $nextTaskNumber): void
    {
        $this->nextTaskNumber = $nextTaskNumber;
    }

    public function getCreated(): DateTime
    {
        return $this->created;
    }
}

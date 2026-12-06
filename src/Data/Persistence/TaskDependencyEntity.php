<?php
declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use DateTime;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'task_dependency')]
class TaskDependencyEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $taskId,
        private int $dependsOnTaskId,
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

    public function getTaskId(): int
    {
        return $this->taskId;
    }

    public function getDependsOnTaskId(): int
    {
        return $this->dependsOnTaskId;
    }

    public function getCreated(): DateTime
    {
        return $this->created;
    }
}

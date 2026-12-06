<?php
declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use DateTime;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'project_task')]
class ProjectTaskEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $projectId,
        private int $taskId,
        private int $stateId,
        private string $projectIdValue,
        private int $sequence,
        private DateTime $added,
        private DateTime $stateChangedAt,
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

    public function getProjectId(): int
    {
        return $this->projectId;
    }

    public function getTaskId(): int
    {
        return $this->taskId;
    }

    public function getStateId(): int
    {
        return $this->stateId;
    }

    public function setStateId(int $stateId): void
    {
        $this->stateId = $stateId;
    }

    public function getProjectIdValue(): string
    {
        return $this->projectIdValue;
    }

    public function getSequence(): int
    {
        return $this->sequence;
    }

    public function getAdded(): DateTime
    {
        return $this->added;
    }

    public function getStateChangedAt(): DateTime
    {
        return $this->stateChangedAt;
    }

    public function setStateChangedAt(DateTime $stateChangedAt): void
    {
        $this->stateChangedAt = $stateChangedAt;
    }
}

<?php
declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'project_state')]
class ProjectStateEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $projectId,
        private string $name,
        private ProjectStateKind $kind,
        private int $position,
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

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getKind(): ProjectStateKind
    {
        return $this->kind;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): void
    {
        $this->position = $position;
    }

    public function isMandatory(): bool
    {
        return $this->kind->isMandatory();
    }
}

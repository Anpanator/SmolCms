<?php
declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'project_task_field')]
class ProjectTaskFieldEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $projectId,
        private string $name,
        private ProjectFieldType $fieldType,
        private ?string $options,
        private int $required,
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

    public function getFieldType(): ProjectFieldType
    {
        return $this->fieldType;
    }

    public function setFieldType(ProjectFieldType $fieldType): void
    {
        $this->fieldType = $fieldType;
    }

    public function getOptions(): ?string
    {
        return $this->options;
    }

    public function setOptions(?string $options): void
    {
        $this->options = $options;
    }

    public function getRequired(): int
    {
        return $this->required;
    }

    public function setRequired(int $required): void
    {
        $this->required = $required;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): void
    {
        $this->position = $position;
    }
}

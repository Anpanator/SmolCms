<?php
declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'task_field_value')]
class TaskFieldValueEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $taskId,
        private int $fieldId,
        private ?string $value,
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

    public function getFieldId(): int
    {
        return $this->fieldId;
    }

    public function getValue(): ?string
    {
        return $this->value;
    }

    public function setValue(?string $value): void
    {
        $this->value = $value;
    }
}

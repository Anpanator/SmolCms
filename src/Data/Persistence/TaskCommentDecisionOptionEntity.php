<?php
declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'task_comment_decision_option')]
class TaskCommentDecisionOptionEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $decisionId,
        private string $label,
        private ?string $text,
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

    public function getDecisionId(): int
    {
        return $this->decisionId;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    public function getPosition(): int
    {
        return $this->position;
    }
}

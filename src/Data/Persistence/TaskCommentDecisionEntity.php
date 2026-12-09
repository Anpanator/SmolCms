<?php
declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use DateTime;
use SmolCms\Data\Constant\TaskCommentDecisionType;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'task_comment_decision')]
class TaskCommentDecisionEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $commentId,
        private TaskCommentDecisionType $type,
        private ?int $chosenOptionId,
        private ?int $decidedById,
        private ?DateTime $decidedAt,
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

    public function getCommentId(): int
    {
        return $this->commentId;
    }

    public function getType(): TaskCommentDecisionType
    {
        return $this->type;
    }

    public function getChosenOptionId(): ?int
    {
        return $this->chosenOptionId;
    }

    public function getDecidedById(): ?int
    {
        return $this->decidedById;
    }

    public function getDecidedAt(): ?DateTime
    {
        return $this->decidedAt;
    }

    public function getCreated(): DateTime
    {
        return $this->created;
    }
}

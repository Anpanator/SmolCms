<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTime;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Persistence\TaskCommentDecisionEntity;
use SmolCms\Data\Persistence\TaskCommentDecisionOptionEntity;
use SmolCms\Data\Persistence\TaskCommentEntity;

readonly class TaskCommentEntityService extends EntityService
{
    /** @return list<TaskCommentEntity> */
    public function findForTask(int $taskId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskCommentEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->withParameters(['task_id' => $taskId])
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    public function findOneForTask(int $taskId, int $commentId): ?TaskCommentEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskCommentEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['task_id' => $taskId, 'id' => $commentId])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    public function findDecisionForComment(int $commentId): ?TaskCommentDecisionEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskCommentDecisionEntity::class)
            ->andWhereColumn('comment_id', QueryCriteria::OPERATOR_EQUALS, 'comment_id')
            ->withParameters(['comment_id' => $commentId])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    /**
     * @param list<int> $commentIds
     * @return array<int, TaskCommentDecisionEntity> Keyed by comment ID.
     */
    public function findDecisionsForComments(array $commentIds): array
    {
        $result = [];
        foreach ($this->chunkIds($commentIds) as $chunk) {
            $placeholders = [];
            $parameters = [];
            foreach ($chunk as $index => $commentId) {
                $parameterName = 'comment_id_' . $index;
                $placeholders[] = ':' . $parameterName;
                $parameters[$parameterName] = $commentId;
            }
            $criteria = new QueryCriteria();
            $criteria->select(TaskCommentDecisionEntity::class)
                ->andWhereRaw('comment_id IN (' . implode(', ', $placeholders) . ')')
                ->withParameters($parameters);
            foreach ($this->execute($criteria) ?? [] as $decision) {
                $result[$decision->getCommentId()] = $decision;
            }
        }
        return $result;
    }

    /** @return list<TaskCommentDecisionOptionEntity> */
    public function findOptionsForDecision(int $decisionId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskCommentDecisionOptionEntity::class)
            ->andWhereColumn('decision_id', QueryCriteria::OPERATOR_EQUALS, 'decision_id')
            ->withParameters(['decision_id' => $decisionId])
            ->orderByColumn('position')
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    /**
     * @param list<int> $decisionIds
     * @return array<int, list<TaskCommentDecisionOptionEntity>> Keyed by decision ID.
     */
    public function findOptionsForDecisions(array $decisionIds): array
    {
        $result = [];
        foreach ($this->chunkIds($decisionIds) as $chunk) {
            $placeholders = [];
            $parameters = [];
            foreach ($chunk as $index => $decisionId) {
                $parameterName = 'decision_id_' . $index;
                $placeholders[] = ':' . $parameterName;
                $parameters[$parameterName] = $decisionId;
            }
            $criteria = new QueryCriteria();
            $criteria->select(TaskCommentDecisionOptionEntity::class)
                ->andWhereRaw('decision_id IN (' . implode(', ', $placeholders) . ')')
                ->withParameters($parameters)
                ->orderByColumn('position')
                ->orderByColumn('id');
            foreach ($this->execute($criteria) ?? [] as $option) {
                $result[$option->getDecisionId()][] = $option;
            }
        }
        return $result;
    }

    public function findOptionForDecision(int $decisionId, int $optionId): ?TaskCommentDecisionOptionEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskCommentDecisionOptionEntity::class)
            ->andWhereColumn('decision_id', QueryCriteria::OPERATOR_EQUALS, 'decision_id')
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['decision_id' => $decisionId, 'id' => $optionId])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    /**
     * Stores the first successful choice. The conditional update makes
     * concurrent resolutions race safely: exactly one gets true.
     */
    public function resolveIfUndecided(
        TaskCommentDecisionEntity $decision,
        int $chosenOptionId,
        int $decidedById,
        DateTime $decidedAt,
    ): bool
    {
        $criteria = new QueryCriteria();
        $criteria->update(TaskCommentDecisionEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('chosen_option_id', QueryCriteria::OPERATOR_IS_NULL)
            ->withParameters([
                'id' => $decision->getId(),
                'comment_id' => $decision->getCommentId(),
                'type' => $decision->getType()->value,
                'chosen_option_id' => $chosenOptionId,
                'decided_by_id' => $decidedById,
                'decided_at' => $decidedAt->format(DateTimeFormat::SQL),
                'created' => $decision->getCreated()->format(DateTimeFormat::SQL),
            ]);
        $statement = $this->prepare($criteria);
        $statement->execute();
        return $statement->rowCount() > 0;
    }

    public function deleteForTask(int $taskId): void
    {
        $this->withinTransaction(function () use ($taskId): void {
            $optionCriteria = new QueryCriteria();
            $optionCriteria->delete(TaskCommentDecisionOptionEntity::class)
                ->andWhereRaw(
                    'decision_id IN (SELECT id FROM task_comment_decision WHERE comment_id IN '
                    . '(SELECT id FROM task_comment WHERE task_id = :task_id))'
                )
                ->withParameters(['task_id' => $taskId]);
            $this->execute($optionCriteria);

            $decisionCriteria = new QueryCriteria();
            $decisionCriteria->delete(TaskCommentDecisionEntity::class)
                ->andWhereRaw(
                    'comment_id IN (SELECT id FROM task_comment WHERE task_id = :task_id)'
                )
                ->withParameters(['task_id' => $taskId]);
            $this->execute($decisionCriteria);

            $criteria = new QueryCriteria();
            $criteria->delete(TaskCommentEntity::class)
                ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
                ->withParameters(['task_id' => $taskId]);
            $this->execute($criteria);
        });
    }

    public function deleteOne(int $taskId, int $commentId): bool
    {
        return $this->withinTransaction(function () use ($taskId, $commentId): bool {
            $optionCriteria = new QueryCriteria();
            $optionCriteria->delete(TaskCommentDecisionOptionEntity::class)
                ->andWhereRaw(
                    'decision_id IN (SELECT id FROM task_comment_decision WHERE comment_id = :comment_id)'
                )
                ->withParameters(['comment_id' => $commentId]);
            $this->execute($optionCriteria);

            $decisionCriteria = new QueryCriteria();
            $decisionCriteria->delete(TaskCommentDecisionEntity::class)
                ->andWhereColumn('comment_id', QueryCriteria::OPERATOR_EQUALS, 'comment_id')
                ->withParameters(['comment_id' => $commentId]);
            $this->execute($decisionCriteria);

            $criteria = new QueryCriteria();
            $criteria->delete(TaskCommentEntity::class)
                ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
                ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
                ->withParameters(['task_id' => $taskId, 'id' => $commentId]);
            $statement = $this->prepare($criteria);
            $statement->execute();
            return $statement->rowCount() > 0;
        });
    }

    /**
     * Returns the IDs of tasks that have at least one decision comment that has
     * not been resolved yet. The lookup is batched for board projections.
     *
     * @param list<int> $taskIds
     * @return list<int>
     */
    public function findTaskIdsWithUnresolvedDecisions(array $taskIds): array
    {
        $result = [];
        foreach ($this->chunkIds($taskIds) as $chunk) {
            $placeholders = [];
            $parameters = [];
            foreach ($chunk as $index => $taskId) {
                $parameterName = 'task_id_' . $index;
                $placeholders[] = ':' . $parameterName;
                $parameters[$parameterName] = $taskId;
            }
            $criteria = new QueryCriteria();
            $criteria->select(TaskCommentEntity::class)
                ->andWhereRaw('task_id IN (' . implode(', ', $placeholders) . ')')
                ->andWhereRaw(
                    'EXISTS (SELECT 1 FROM task_comment_decision unresolved_decision'
                    . ' WHERE unresolved_decision.comment_id = task_comment.id'
                    . ' AND unresolved_decision.chosen_option_id IS NULL)'
                )
                ->withParameters($parameters);
            foreach ($this->execute($criteria) ?? [] as $comment) {
                $result[$comment->getTaskId()] = true;
            }
        }
        ksort($result);
        return array_keys($result);
    }

    /**
     * @param list<int> $ids
     * @return list<list<int>>
     */
    private function chunkIds(array $ids): array
    {
        $unique = $ids
            |> array_filter(?, static fn(int $id): bool => $id > 0)
            |> array_unique(...)
            |> array_values(...);
        return $unique === [] ? [] : array_chunk($unique, 500);
    }
}

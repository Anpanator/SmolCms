<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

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

    public function deleteForTask(int $taskId): void
    {
        $criteria = new QueryCriteria();
        $criteria->delete(TaskCommentEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->withParameters(['task_id' => $taskId]);
        $this->execute($criteria);
    }

    public function deleteOne(int $taskId, int $commentId): bool
    {
        $criteria = new QueryCriteria();
        $criteria->delete(TaskCommentEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['task_id' => $taskId, 'id' => $commentId]);
        $statement = $this->prepare($criteria);
        $statement->execute();
        return $statement->rowCount() > 0;
    }
}

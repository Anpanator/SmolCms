<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Data\Persistence\TaskDependencyEntity;

readonly class TaskDependencyEntityService extends EntityService
{
    /** @return list<TaskDependencyEntity> */
    public function findForTask(int $taskId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskDependencyEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->withParameters(['task_id' => $taskId])
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    /**
     * @param list<int> $taskIds
     * @return list<TaskDependencyEntity>
     */
    public function findForTaskIds(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $parameters = [];
        $placeholders = [];
        foreach ($taskIds |> array_unique(...) |> array_values(...) as $index => $taskId) {
            $name = 'dependency_task_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $taskId;
        }
        $criteria = new QueryCriteria();
        $criteria->select(TaskDependencyEntity::class)
            ->andWhereRaw('task_id IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters)
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    /** @return list<TaskDependencyEntity> */
    public function findDependentsOf(int $taskId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskDependencyEntity::class)
            ->andWhereColumn('depends_on_task_id', QueryCriteria::OPERATOR_EQUALS, 'depends_on_task_id')
            ->withParameters(['depends_on_task_id' => $taskId])
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    public function findOne(int $taskId, int $dependsOnTaskId): ?TaskDependencyEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskDependencyEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->andWhereColumn('depends_on_task_id', QueryCriteria::OPERATOR_EQUALS, 'depends_on_task_id')
            ->withParameters(['task_id' => $taskId, 'depends_on_task_id' => $dependsOnTaskId])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    public function delete(int $taskId, int $dependsOnTaskId): bool
    {
        $dependency = $this->findOne($taskId, $dependsOnTaskId);
        if ($dependency === null) {
            return false;
        }
        $criteria = new QueryCriteria();
        $criteria->delete(TaskDependencyEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $dependency->getId()]);
        $this->execute($criteria);
        return true;
    }

    public function deleteForTask(int $taskId): void
    {
        $criteria = new QueryCriteria();
        $criteria->delete(TaskDependencyEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->withParameters(['task_id' => $taskId]);
        $this->execute($criteria);
    }

    public function deleteWhereDependsOn(int $taskId): void
    {
        $criteria = new QueryCriteria();
        $criteria->delete(TaskDependencyEntity::class)
            ->andWhereColumn('depends_on_task_id', QueryCriteria::OPERATOR_EQUALS, 'depends_on_task_id')
            ->withParameters(['depends_on_task_id' => $taskId]);
        $this->execute($criteria);
    }
}

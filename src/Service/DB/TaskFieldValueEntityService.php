<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Data\Persistence\TaskFieldValueEntity;

readonly class TaskFieldValueEntityService extends EntityService
{
    /** @return list<TaskFieldValueEntity> */
    public function findForTask(int $taskId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskFieldValueEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->withParameters(['task_id' => $taskId])
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    /**
     * @param list<int> $taskIds
     * @return list<TaskFieldValueEntity>
     */
    public function findForTasks(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $parameters = [];
        $placeholders = [];
        foreach ($taskIds |> array_unique(...) |> array_values(...) as $index => $taskId) {
            $name = 'value_task_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $taskId;
        }
        $criteria = new QueryCriteria();
        $criteria->select(TaskFieldValueEntity::class)
            ->andWhereRaw('task_id IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters)
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    public function findOne(int $taskId, int $fieldId): ?TaskFieldValueEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskFieldValueEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->andWhereColumn('field_id', QueryCriteria::OPERATOR_EQUALS, 'field_id')
            ->withParameters(['task_id' => $taskId, 'field_id' => $fieldId])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    public function deleteOne(int $taskId, int $fieldId): bool
    {
        $value = $this->findOne($taskId, $fieldId);
        if ($value === null) {
            return false;
        }
        $criteria = new QueryCriteria();
        $criteria->delete(TaskFieldValueEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $value->getId()]);
        $this->execute($criteria);
        return true;
    }

    public function deleteForTask(int $taskId): void
    {
        $criteria = new QueryCriteria();
        $criteria->delete(TaskFieldValueEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->withParameters(['task_id' => $taskId]);
        $this->execute($criteria);
    }

    public function deleteForField(int $fieldId): void
    {
        $criteria = new QueryCriteria();
        $criteria->delete(TaskFieldValueEntity::class)
            ->andWhereColumn('field_id', QueryCriteria::OPERATOR_EQUALS, 'field_id')
            ->withParameters(['field_id' => $fieldId]);
        $this->execute($criteria);
    }

    /** @return list<TaskFieldValueEntity> */
    public function findForField(int $fieldId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskFieldValueEntity::class)
            ->andWhereColumn('field_id', QueryCriteria::OPERATOR_EQUALS, 'field_id')
            ->withParameters(['field_id' => $fieldId])
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }
}

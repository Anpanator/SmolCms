<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Data\Persistence\TaskEntity;

readonly class TaskEntityService extends EntityService
{
    public function findOneById(int $id): ?TaskEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    /**
     * @param list<int> $ids
     * @return array<int, TaskEntity> Keyed by task ID.
     */
    public function findByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $parameters = [];
        $placeholders = [];
        foreach (array_values(array_unique($ids)) as $index => $id) {
            $name = 'task_id_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $id;
        }
        $criteria = new QueryCriteria();
        $criteria->select(TaskEntity::class)
            ->andWhereRaw('id IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters);
        $result = [];
        foreach ($this->execute($criteria) ?? [] as $task) {
            $id = $task->getId();
            if ($id !== null) {
                $result[$id] = $task;
            }
        }
        return $result;
    }
}

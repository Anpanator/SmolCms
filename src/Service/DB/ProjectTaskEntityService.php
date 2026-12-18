<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Data\Persistence\ProjectTaskEntity;

readonly class ProjectTaskEntityService extends EntityService
{
    /** @return list<ProjectTaskEntity> */
    public function findForProject(int $projectId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->withParameters(['project_id' => $projectId])
            ->orderByColumn('sequence');
        return $this->execute($criteria) ?? [];
    }

    /** @return list<ProjectTaskEntity> */
    public function findForTask(int $taskId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->withParameters(['task_id' => $taskId])
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    public function countForTask(int $taskId): int
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->withParameters(['task_id' => $taskId]);
        return $this->countResults($criteria);
    }

    public function findOne(int $projectId, int $taskId): ?ProjectTaskEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->withParameters(['project_id' => $projectId, 'task_id' => $taskId])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    /**
     * @param list<int> $taskIds
     * @return list<ProjectTaskEntity>
     */
    public function findForTaskIds(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $parameters = [];
        $placeholders = [];
        foreach ($taskIds |> array_unique(...) |> array_values(...) as $index => $taskId) {
            $name = 'membership_task_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $taskId;
        }
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskEntity::class)
            ->andWhereRaw('task_id IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters)
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    /** @return list<ProjectTaskEntity> */
    public function findByProjectIdValue(string $projectIdValue): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskEntity::class)
            ->andWhereColumn('project_id_value', QueryCriteria::OPERATOR_EQUALS, 'project_id_value')
            ->withParameters(['project_id_value' => $projectIdValue])
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    public function findOneByProjectIdValue(string $projectIdValue): ?ProjectTaskEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskEntity::class)
            // Keep the global lookup case-insensitive even if an existing
            // database has not had its column collation changed.
            ->andWhereRaw('project_id_value COLLATE NOCASE = :project_id_value')
            ->withParameters(['project_id_value' => $projectIdValue])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    /** @return list<ProjectTaskEntity> */
    public function findForProjectState(
        int $projectId,
        int $stateId,
        ?int $limit = null,
        int $offset = 0,
    ): array {
        return $this->findForProjectStateFiltered($projectId, $stateId, null, [], $limit, $offset);
    }

    /**
     * Board column query with an optional text search (task title or Project ID)
     * and custom field value filters. Each field filter is matched against the
     * task's field value using the field type's semantics: text is a partial,
     * Unicode-aware case-insensitive match; numbers compare numerically; every
     * other type matches exactly.
     *
     * @param list<array{fieldId: int, fieldType: string, value: string}> $fieldFilters
     * @return list<ProjectTaskEntity>
     */
    public function findForProjectStateFiltered(
        int     $projectId,
        int     $stateId,
        ?string $query = null,
        array   $fieldFilters = [],
        ?int    $limit = null,
        int     $offset = 0,
    ): array {
        $criteria = $this->buildProjectStateCriteria($projectId, $stateId, $query, $fieldFilters)
            ->orderByRaw('state_changed_at', QueryCriteria::ORDER_DESC)
            ->orderByColumn('id', QueryCriteria::ORDER_DESC);
        if ($limit !== null) {
            $criteria->maxResults($limit)->skipResults($offset);
        }
        return $this->execute($criteria) ?? [];
    }

    public function countForProjectState(int $projectId, int $stateId): int
    {
        return $this->countForProjectStateFiltered($projectId, $stateId);
    }

    /** @param list<array{fieldId: int, fieldType: string, value: string}> $fieldFilters */
    public function countForProjectStateFiltered(
        int     $projectId,
        int     $stateId,
        ?string $query = null,
        array   $fieldFilters = [],
    ): int {
        return $this->countResults(
            $this->buildProjectStateCriteria($projectId, $stateId, $query, $fieldFilters),
        );
    }

    /** @param list<array{fieldId: int, fieldType: string, value: string}> $fieldFilters */
    private function buildProjectStateCriteria(
        int     $projectId,
        int     $stateId,
        ?string $query,
        array   $fieldFilters,
    ): QueryCriteria {
        $parameters = ['project_id' => $projectId, 'state_id' => $stateId];
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->andWhereColumn('state_id', QueryCriteria::OPERATOR_EQUALS, 'state_id');

        if ($query !== null && $query !== '') {
            $parameters['board_query'] = SqlHelper::foldCaseLikePattern($query);
            $criteria->andWhereRaw(
                '(EXISTS (SELECT 1 FROM task board_task WHERE board_task.id = project_task.task_id'
                . ' AND ' . SqlHelper::foldCaseSql('board_task.title')
                . " LIKE :board_query ESCAPE '\\')"
                . ' OR ' . SqlHelper::foldCaseSql('project_task.project_id_value')
                . " LIKE :board_query ESCAPE '\\')"
            );
        }

        foreach (array_values($fieldFilters) as $index => $filter) {
            $alias = 'board_field_' . $index;
            $idParameter = 'board_field_id_' . $index;
            $valueParameter = 'board_field_value_' . $index;
            $parameters[$idParameter] = $filter['fieldId'];
            $parameters[$valueParameter] = $filter['value'];
            $condition = 'EXISTS (SELECT 1 FROM task_field_value ' . $alias
                . ' WHERE ' . $alias . '.task_id = project_task.task_id'
                . ' AND ' . $alias . '.field_id = :' . $idParameter;
            if ($filter['fieldType'] === 'text') {
                $parameters[$valueParameter] = SqlHelper::foldCaseLikePattern($filter['value']);
                $condition .= ' AND ' . SqlHelper::foldCaseSql($alias . '.value')
                    . " LIKE :$valueParameter ESCAPE '\\'";
            } elseif ($filter['fieldType'] === 'number') {
                $condition .= ' AND CAST(' . $alias . ".value AS REAL) = CAST(:$valueParameter AS REAL)";
            } else {
                $condition .= ' AND ' . $alias . ".value = :$valueParameter";
            }
            $criteria->andWhereRaw($condition . ')');
        }

        return $criteria->withParameters($parameters);
    }

    public function findMaxSequenceForProject(int $projectId): int
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->withParameters(['project_id' => $projectId])
            ->orderByColumn('sequence', QueryCriteria::ORDER_DESC)
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0]?->getSequence() ?? 0;
    }

    public function deleteMembership(int $projectId, int $taskId): bool
    {
        $criteria = new QueryCriteria();
        $criteria->delete(ProjectTaskEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->withParameters(['project_id' => $projectId, 'task_id' => $taskId]);
        $statement = $this->prepare($criteria);
        $statement->execute();
        return $statement->rowCount() > 0;
    }

    public function deleteForTask(int $taskId): void
    {
        $criteria = new QueryCriteria();
        $criteria->delete(ProjectTaskEntity::class)
            ->andWhereColumn('task_id', QueryCriteria::OPERATOR_EQUALS, 'task_id')
            ->withParameters(['task_id' => $taskId]);
        $this->execute($criteria);
    }

    /** @return list<ProjectTaskEntity> */
    public function findForProjects(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $parameters = [];
        $placeholders = [];
        foreach ($projectIds |> array_unique(...) |> array_values(...) as $index => $projectId) {
            $name = 'membership_project_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $projectId;
        }
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskEntity::class)
            ->andWhereRaw('project_id IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters)
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }
}

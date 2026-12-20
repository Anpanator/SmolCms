<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Data\Persistence\TaskEntity;

readonly class TaskEntityService extends EntityService
{
    /**
     * Searches tasks that belong to at least one visible project. Every filter
     * is optional; project and state membership filters are expressed as
     * indexed EXISTS subqueries so one task still produces one result row.
     * Custom-field filters use the same value semantics as the board.
     *
     * @param list<int> $visibleProjectIds
     * @param list<array{fieldId: int, fieldType: string, value: string}> $fieldFilters
     * @return array{tasks: list<TaskEntity>, total: int}
     */
    public function search(
        array   $visibleProjectIds,
        ?int    $projectId = null,
        ?string $projectIdValue = null,
        ?int    $stateId = null,
        ?string $stateName = null,
        ?string $titleQuery = null,
        ?int    $priorityMin = null,
        ?int    $priorityMax = null,
        ?string $createdFrom = null,
        ?string $createdToExclusive = null,
        array   $fieldFilters = [],
        int     $limit = 25,
        int     $offset = 0,
    ): array
    {
        if ($visibleProjectIds === []) {
            return ['tasks' => [], 'total' => 0];
        }

        $criteria = $this->buildSearchCriteria(
            $visibleProjectIds,
            $projectId,
            $projectIdValue,
            $stateId,
            $stateName,
            $titleQuery,
            $priorityMin,
            $priorityMax,
            $createdFrom,
            $createdToExclusive,
            $fieldFilters,
        );
        $criteria->orderByColumn('created', QueryCriteria::ORDER_DESC)
            ->orderByColumn('id', QueryCriteria::ORDER_DESC)
            ->maxResults($limit)
            ->skipResults($offset);

        $countCriteria = $this->buildSearchCriteria(
            $visibleProjectIds,
            $projectId,
            $projectIdValue,
            $stateId,
            $stateName,
            $titleQuery,
            $priorityMin,
            $priorityMax,
            $createdFrom,
            $createdToExclusive,
            $fieldFilters,
        );

        return [
            'tasks' => $this->execute($criteria) ?? [],
            'total' => $this->countResults($countCriteria),
        ];
    }

    /**
     * Returns at most $limit distinct visible tasks whose title or a visible
     * membership's Project ID contains the literal Unicode-case-folded query.
     *
     * @param list<int> $visibleProjectIds
     * @return list<TaskEntity>
     */
    public function suggest(array $visibleProjectIds, string $query, int $limit): array
    {
        if ($visibleProjectIds === []) {
            return [];
        }

        $parameters = ['suggest_query' => SqlHelper::foldCaseLikePattern($query)];
        $visiblePlaceholders = $this->buildIntegerPlaceholders(
            'suggest_visible',
            $visibleProjectIds,
            $parameters,
        );
        $membershipPlaceholders = $this->buildIntegerPlaceholders(
            'suggest_membership_visible',
            $visibleProjectIds,
            $parameters,
        );
        $criteria = new QueryCriteria();
        $criteria->select(TaskEntity::class)
            ->andWhereRaw(
                'EXISTS (SELECT 1 FROM project_task pt_suggest_visible'
                . ' WHERE pt_suggest_visible.task_id = task.id'
                . ' AND pt_suggest_visible.project_id IN (' . $visiblePlaceholders . '))'
            )
            ->andWhereRaw(
                '(' . SqlHelper::foldCaseSql('task.title') . " LIKE :suggest_query ESCAPE '\\'"
                . ' OR EXISTS (SELECT 1 FROM project_task pt_suggest_value'
                . ' WHERE pt_suggest_value.task_id = task.id'
                . ' AND pt_suggest_value.project_id IN (' . $membershipPlaceholders . ')'
                . ' AND ' . SqlHelper::foldCaseSql('pt_suggest_value.project_id_value')
                . " LIKE :suggest_query ESCAPE '\\'))"
            )
            ->withParameters($parameters)
            ->orderByRaw(SqlHelper::foldCaseSql('task.title'), QueryCriteria::ORDER_ASC)
            ->orderByColumn('id', QueryCriteria::ORDER_ASC)
            ->maxResults($limit);

        return $this->execute($criteria) ?? [];
    }

    public function deleteById(int $id): bool
    {
        $criteria = new QueryCriteria();
        $criteria->delete(TaskEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id]);
        $statement = $this->prepare($criteria);
        $statement->execute();
        return $statement->rowCount() > 0;
    }

    /**
     * @param list<int> $visibleProjectIds
     * @param list<array{fieldId: int, fieldType: string, value: string}> $fieldFilters
     */
    private function buildSearchCriteria(
        array   $visibleProjectIds,
        ?int    $projectId,
        ?string $projectIdValue,
        ?int    $stateId,
        ?string $stateName,
        ?string $titleQuery,
        ?int    $priorityMin,
        ?int    $priorityMax,
        ?string $createdFrom,
        ?string $createdToExclusive,
        array   $fieldFilters = [],
    ): QueryCriteria
    {
        $criteria = new QueryCriteria();
        $criteria->select(TaskEntity::class);
        $parameters = [];

        $criteria->andWhereRaw(
            'EXISTS (SELECT 1 FROM project_task pt_visible WHERE pt_visible.task_id = task.id'
            . ' AND pt_visible.project_id IN ('
            . $this->buildIntegerPlaceholders('search_visible', $visibleProjectIds, $parameters)
            . '))'
        );

        if ($projectId !== null) {
            $parameters['search_project'] = $projectId;
            $criteria->andWhereRaw(
                'EXISTS (SELECT 1 FROM project_task pt_project WHERE pt_project.task_id = task.id'
                . ' AND pt_project.project_id = :search_project)'
            );
        }

        if ($projectIdValue !== null) {
            $parameters['search_project_id_value'] = $projectIdValue;
            $valueCondition = 'EXISTS (SELECT 1 FROM project_task pt_value'
                . ' WHERE pt_value.task_id = task.id'
                . ' AND pt_value.project_id_value = :search_project_id_value'
                . ' AND pt_value.project_id IN ('
                . $this->buildIntegerPlaceholders('search_value_visible', $visibleProjectIds, $parameters)
                . ')';
            if ($projectId !== null) {
                $parameters['search_value_project'] = $projectId;
                $valueCondition .= ' AND pt_value.project_id = :search_value_project';
            }
            $criteria->andWhereRaw($valueCondition . ')');
        }

        if ($stateId !== null) {
            $parameters['search_state'] = $stateId;
            $stateCondition = 'EXISTS (SELECT 1 FROM project_task pt_state'
                . ' WHERE pt_state.task_id = task.id'
                . ' AND pt_state.state_id = :search_state'
                . ' AND pt_state.project_id IN ('
                . $this->buildIntegerPlaceholders('search_state_visible', $visibleProjectIds, $parameters)
                . ')';
            if ($projectId !== null) {
                $parameters['search_state_project'] = $projectId;
                $stateCondition .= ' AND pt_state.project_id = :search_state_project';
            }
            $criteria->andWhereRaw($stateCondition . ')');
        }

        if ($stateName !== null) {
            $parameters['search_state_name'] = $stateName;
            $stateNameCondition = 'EXISTS (SELECT 1 FROM project_task pt_state_name'
                . ' JOIN project_state ps_state_name ON ps_state_name.id = pt_state_name.state_id'
                . ' WHERE pt_state_name.task_id = task.id'
                . ' AND ps_state_name.name = :search_state_name COLLATE NOCASE'
                . ' AND pt_state_name.project_id IN ('
                . $this->buildIntegerPlaceholders(
                    'search_state_name_visible',
                    $visibleProjectIds,
                    $parameters,
                )
                . ')';
            if ($projectId !== null) {
                $parameters['search_state_name_project'] = $projectId;
                $stateNameCondition .= ' AND pt_state_name.project_id = :search_state_name_project';
            }
            $criteria->andWhereRaw($stateNameCondition . ')');
        }

        if ($titleQuery !== null && $titleQuery !== '') {
            $parameters['search_title'] = SqlHelper::foldCaseLikePattern($titleQuery);
            $criteria->andWhereRaw(
                SqlHelper::foldCaseSql('title') . " LIKE :search_title ESCAPE '\\'"
            );
        }
        if ($priorityMin !== null) {
            $parameters['search_priority_min'] = $priorityMin;
            $criteria->andWhereColumn(
                'priority',
                QueryCriteria::OPERATOR_GREATER_THAN_OR_EQUALS,
                'search_priority_min',
            );
        }
        if ($priorityMax !== null) {
            $parameters['search_priority_max'] = $priorityMax;
            $criteria->andWhereColumn(
                'priority',
                QueryCriteria::OPERATOR_LESS_THAN_OR_EQUALS,
                'search_priority_max',
            );
        }
        if ($createdFrom !== null) {
            $parameters['search_created_from'] = $createdFrom;
            $criteria->andWhereColumn(
                'created',
                QueryCriteria::OPERATOR_GREATER_THAN_OR_EQUALS,
                'search_created_from',
            );
        }
        if ($createdToExclusive !== null) {
            $parameters['search_created_to'] = $createdToExclusive;
            $criteria->andWhereColumn('created', QueryCriteria::OPERATOR_LESS_THAN, 'search_created_to');
        }

        foreach (array_values($fieldFilters) as $index => $filter) {
            $alias = 'search_field_' . $index;
            $idParameter = 'search_field_id_' . $index;
            $valueParameter = 'search_field_value_' . $index;
            $parameters[$idParameter] = $filter['fieldId'];
            $parameters[$valueParameter] = $filter['value'];
            $condition = 'EXISTS (SELECT 1 FROM task_field_value ' . $alias
                . ' WHERE ' . $alias . '.task_id = task.id'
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

    /**
     * @param list<int> $values
     * @param array<string, int> $parameters
     */
    private function buildIntegerPlaceholders(string $prefix, array $values, array &$parameters): string
    {
        $placeholders = [];
        foreach (array_values($values) as $index => $value) {
            $name = $prefix . '_' . $index;
            $parameters[$name] = $value;
            $placeholders[] = ':' . $name;
        }
        return implode(', ', $placeholders);
    }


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
        foreach ($ids |> array_unique(...) |> array_values(...) as $index => $id) {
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

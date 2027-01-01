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

        return [
            'tasks' => $this->execute($criteria) ?? [],
            'total' => $this->countResults($criteria),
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

        $criteria = new QueryCriteria();
        $criteria->select(TaskEntity::class);
        $visiblePlaceholders = $criteria->addInListParameters('suggest_visible', $visibleProjectIds);
        $membershipPlaceholders = $criteria->addInListParameters(
            'suggest_membership_visible',
            $visibleProjectIds,
        );
        $criteria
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
            ->withParameters(['suggest_query' => SqlHelper::foldCaseLikePattern($query)])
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

        $criteria->andWhereRaw($this->buildVisibleMembershipCondition(
            $criteria,
            alias: 'pt_visible',
            parameterPrefix: 'search',
            visibleProjectIds: $visibleProjectIds,
            projectId: null,
            parameters: $parameters,
        ));

        if ($projectId !== null) {
            $parameters['search_project'] = $projectId;
            $criteria->andWhereRaw(
                'EXISTS (SELECT 1 FROM project_task pt_project WHERE pt_project.task_id = task.id'
                . ' AND pt_project.project_id = :search_project)'
            );
        }

        if ($projectIdValue !== null) {
            $parameters['search_project_id_value'] = $projectIdValue;
            $criteria->andWhereRaw($this->buildVisibleMembershipCondition(
                $criteria,
                alias: 'pt_value',
                parameterPrefix: 'search_value',
                visibleProjectIds: $visibleProjectIds,
                projectId: $projectId,
                parameters: $parameters,
                membershipCondition: 'pt_value.project_id_value = :search_project_id_value',
            ));
        }

        if ($stateId !== null) {
            $parameters['search_state'] = $stateId;
            $criteria->andWhereRaw($this->buildVisibleMembershipCondition(
                $criteria,
                alias: 'pt_state',
                parameterPrefix: 'search_state',
                visibleProjectIds: $visibleProjectIds,
                projectId: $projectId,
                parameters: $parameters,
                membershipCondition: 'pt_state.state_id = :search_state',
            ));
        }

        if ($stateName !== null) {
            $parameters['search_state_name'] = $stateName;
            $criteria->andWhereRaw($this->buildVisibleMembershipCondition(
                $criteria,
                alias: 'pt_state_name',
                parameterPrefix: 'search_state_name',
                visibleProjectIds: $visibleProjectIds,
                projectId: $projectId,
                parameters: $parameters,
                joins: ' JOIN project_state ps_state_name ON ps_state_name.id = pt_state_name.state_id',
                membershipCondition: 'ps_state_name.name = :search_state_name COLLATE NOCASE',
            ));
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

        TaskFieldFilterSql::addConditions(
            $criteria,
            $parameters,
            $fieldFilters,
            'search_field',
            'task.id',
        );

        return $criteria->withParameters($parameters);
    }

    /**
     * @param list<int> $visibleProjectIds
     * @param array<string, int> $parameters
     */
    private function buildVisibleMembershipCondition(
        QueryCriteria $criteria,
        string $alias,
        string $parameterPrefix,
        array $visibleProjectIds,
        ?int $projectId,
        array &$parameters,
        string $joins = '',
        string $membershipCondition = '',
    ): string {
        $condition = 'EXISTS (SELECT 1 FROM project_task ' . $alias . $joins
            . ' WHERE ' . $alias . '.task_id = task.id';
        if ($membershipCondition !== '') {
            $condition .= ' AND ' . $membershipCondition;
        }
        $condition .= ' AND ' . $alias . '.project_id IN ('
            . $criteria->addInListParameters($parameterPrefix . '_visible', $visibleProjectIds)
            . ')';
        if ($projectId !== null) {
            $projectParameter = $parameterPrefix . '_project';
            $parameters[$projectParameter] = $projectId;
            $condition .= ' AND ' . $alias . '.project_id = :' . $projectParameter;
        }
        return $condition . ')';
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
        return $this->findEntitiesByIds(TaskEntity::class, $ids);
    }
}

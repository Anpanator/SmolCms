<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

/**
 * Adds task custom-field value predicates shared by task search and project boards.
 * Each filter is matched against the task's field value using the field type's
 * semantics: text is a partial, Unicode-aware case-insensitive match; numbers
 * compare numerically; every other type matches exactly.
 */
final class TaskFieldFilterSql
{
    private function __construct()
    {
    }

    /**
     * @param list<array{fieldId: int, fieldType: string, value: string}> $fieldFilters
     * @param array<string, scalar|null> $parameters
     */
    public static function addConditions(
        QueryCriteria $criteria,
        array &$parameters,
        array $fieldFilters,
        string $aliasPrefix,
        string $taskIdExpression,
    ): void {
        foreach (array_values($fieldFilters) as $index => $filter) {
            $alias = $aliasPrefix . '_' . $index;
            $idParameter = $aliasPrefix . '_id_' . $index;
            $valueParameter = $aliasPrefix . '_value_' . $index;
            $parameters[$idParameter] = $filter['fieldId'];
            $parameters[$valueParameter] = $filter['value'];
            $condition = 'EXISTS (SELECT 1 FROM task_field_value ' . $alias
                . ' WHERE ' . $alias . '.task_id = ' . $taskIdExpression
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
    }
}

<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Exception\InvalidStateException;

class QueryBuilder
{
    // Used when syntactically a limit is needed, but we don't want one
    private const NO_LIMIT_NUM = PHP_INT_MAX;
    private const PARAMETER_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    public function __construct(
        private readonly EntityAttributeProcessor $entityAttributeProcessor
    )
    {
    }

    public function buildQuery(QueryCriteria $qc): string
    {
        $mainEntity = $qc->getMainEntity();
        $table = $this->entityAttributeProcessor->getEntityTableName($mainEntity);

        $queryParts = [$qc->getType()];

        // Add field names for select
        if ($qc->getType() === QueryCriteria::TYPE_SELECT) {
            $queryParts[] = implode(', ', $this->getEntityFields($mainEntity));
        }
        if ($qc->getType() === QueryCriteria::TYPE_SELECT || $qc->getType() === QueryCriteria::TYPE_DELETE) {
            $queryParts[] = 'FROM';
        }
        $queryParts[] = $table;

        if ($qc->getType() === QueryCriteria::TYPE_UPDATE) {
            $queryParts[] = 'SET';
            $fields = $this->getEntityFields($qc->getMainEntity());
            $fieldPart = [];
            foreach ($fields as $field) {
                $fieldPart[] = "$field = :$field";
            }
            $queryParts[] = implode(',', $fieldPart);
        }
        $whereParts = $this->buildWhereParts($qc);
        if (!empty($whereParts)) {
            $queryParts[] = 'WHERE 1';
            array_push($queryParts, ...$whereParts);
        }

        $orderParts = $this->buildOrderParts($qc);
        if (!empty($orderParts)) {
            $queryParts[] = 'ORDER BY';
            $queryParts[] = implode(', ', $orderParts);
        }

        if ($qc->getLimit() !== null || $qc->getOffset() !== null) {
            $queryParts[] = 'LIMIT';
            if ($qc->getOffset() !== null) {
                $queryParts[] = $qc->getOffset() . ',';
            }
            $queryParts[] = $qc->getLimit() ?? self::NO_LIMIT_NUM;
        }

        return implode(' ', $queryParts);
    }

    public function buildInsertQuery(string $entityClass): string
    {
        $tableName = $this->entityAttributeProcessor->getEntityTableName($entityClass);
        $fields = $this->getEntityFields($entityClass);
        $query = "INSERT INTO $tableName ("
            . implode(', ', $fields) . ') VALUES (:' . implode(', :', $fields)
            . ')';

        return $query;
    }

    /**
     * Builds a `SELECT COUNT(*)` for the table of the criteria's main entity,
     * keeping the criteria's where conditions.
     */
    public function buildCountQuery(QueryCriteria $qc): string
    {
        if ($qc->getType() !== QueryCriteria::TYPE_SELECT) {
            throw new InvalidStateException('Count queries can only be built for SELECT criteria.');
        }
        $table = $this->entityAttributeProcessor->getEntityTableName($qc->getMainEntity());

        $queryParts = ['SELECT', 'COUNT(*)', 'FROM', $table];
        $whereParts = $this->buildWhereParts($qc);
        if (!empty($whereParts)) {
            $queryParts[] = 'WHERE 1';
            array_push($queryParts, ...$whereParts);
        }

        return implode(' ', $queryParts);
    }

    /**
     * @return list<string>
     */
    private function buildWhereParts(QueryCriteria $qc): array
    {
        return $this->buildConditionParts($qc->getWhereConditions(), $qc->getMainEntity());
    }

    /**
     * Renders conditions recursively, so nested groups become parenthesized
     * sub-expressions. Top-level conditions include the leading connector
     * because the query starts with `WHERE 1`; a group omits it.
     *
     * @param list<array<string, string|array<string, mixed>>> $conditions
     * @return list<string>
     */
    private function buildConditionParts(
        array $conditions,
        string $entityClass,
        bool $includeLeadingConnector = true,
    ): array {
        $parts = [];
        foreach ($conditions as $index => $condition) {
            [$connector, $definition] = $this->resolveCondition($condition);
            if ($includeLeadingConnector || $index > 0) {
                $parts[] = $connector;
            }
            $parts[] = $this->buildConditionExpression($definition, $entityClass);
        }
        return $parts;
    }

    /**
     * @param array<string, string|array<string, mixed>> $condition
     * @return array{0: string, 1: string|array<string, mixed>}
     */
    private function resolveCondition(array $condition): array
    {
        if (array_key_exists(QueryCriteria::KEY_AND, $condition)) {
            return ['AND', $condition[QueryCriteria::KEY_AND]];
        }
        if (array_key_exists(QueryCriteria::KEY_OR, $condition)) {
            return ['OR', $condition[QueryCriteria::KEY_OR]];
        }
        throw new InvalidStateException('Where condition is missing its AND/OR connector.');
    }

    /**
     * @param string|array<string, mixed> $definition
     */
    private function buildConditionExpression(string|array $definition, string $entityClass): string
    {
        // Plain strings are the explicit raw-SQL escape hatch.
        if (is_string($definition)) {
            return $definition;
        }

        $type = $definition['type'] ?? null;
        return match ($type) {
            QueryCriteria::CONDITION_TYPE_COLUMN => $this->buildColumnCondition($definition, $entityClass),
            QueryCriteria::CONDITION_TYPE_GROUP => $this->buildGroupCondition($definition, $entityClass),
            default => throw new InvalidStateException('Unknown where condition type.'),
        };
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function buildColumnCondition(array $definition, string $entityClass): string
    {
        $column = $definition['column'] ?? null;
        $operator = $definition['operator'] ?? null;
        $parameter = $definition['parameter'] ?? null;
        if (!is_string($column) || !is_string($operator) || !is_string($parameter)) {
            throw new InvalidStateException('Invalid typed where condition.');
        }

        $this->assertEntityColumn($entityClass, $column);
        if (!in_array($operator, QueryCriteria::COLUMN_OPERATORS, true)) {
            throw new InvalidStateException("Unsupported query operator: $operator");
        }

        if ($operator === QueryCriteria::OPERATOR_IS_NULL) {
            return "$column IS NULL";
        }
        if ($operator === QueryCriteria::OPERATOR_IS_NOT_NULL) {
            return "$column IS NOT NULL";
        }
        if (preg_match(self::PARAMETER_NAME_PATTERN, $parameter) !== 1) {
            throw new InvalidStateException("Invalid query parameter name: $parameter");
        }
        if ($operator === QueryCriteria::OPERATOR_IN) {
            return "$column IN (:$parameter)";
        }
        return "$column $operator :$parameter";
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function buildGroupCondition(array $definition, string $entityClass): string
    {
        $conditions = $definition['conditions'] ?? null;
        if (!is_array($conditions) || $conditions === []) {
            throw new InvalidStateException('A where group must contain at least one condition.');
        }
        return '(' . implode(' ', $this->buildConditionParts($conditions, $entityClass, false)) . ')';
    }

    /**
     * @return list<string>
     */
    private function buildOrderParts(QueryCriteria $qc): array
    {
        if ($qc->getType() !== QueryCriteria::TYPE_SELECT) {
            return [];
        }
        $parts = [];
        foreach ($qc->getOrderBy() as $order) {
            $direction = $order['direction'] ?? null;
            if (!is_string($direction)
                || !in_array($direction, [QueryCriteria::ORDER_ASC, QueryCriteria::ORDER_DESC], true)) {
                throw new InvalidStateException('Invalid order direction.');
            }

            $type = $order['type'] ?? null;
            if ($type === QueryCriteria::ORDER_TYPE_COLUMN) {
                $column = $order['column'] ?? null;
                if (!is_string($column)) {
                    throw new InvalidStateException('Invalid ordered column.');
                }
                $this->assertEntityColumn($qc->getMainEntity(), $column);
                $parts[] = "$column $direction";
                continue;
            }
            if ($type === QueryCriteria::ORDER_TYPE_RAW) {
                $expression = $order['expression'] ?? null;
                if (!is_string($expression)) {
                    throw new InvalidStateException('Invalid raw order expression.');
                }
                $parts[] = "$expression $direction";
                continue;
            }
            throw new InvalidStateException('Unknown order type.');
        }
        return $parts;
    }

    private function assertEntityColumn(string $entityClass, string $column): void
    {
        if (!in_array($column, $this->entityAttributeProcessor->getEntityColumns($entityClass), true)) {
            throw new InvalidStateException("Unknown column $column for entity $entityClass.");
        }
    }

    /**
     * @return array<int, string>
     */
    private function getEntityFields(string $entityClass): array
    {
        return $this->entityAttributeProcessor->getEntityColumns($entityClass);
    }
}

<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Exception\InvalidStateException;

/**
 * Builds parameterized queries.
 *
 * Conditions are combined in insertion order. SQL's `AND` binds tighter than
 * `OR`, so a flat sequence such as `AND a, OR b` is evaluated as `a OR b`.
 * Use {@see andWhereGroup()} / {@see orWhereGroup()} whenever an `OR` must
 * stay scoped to a subset of the conditions. Prefer the typed helpers
 * ({@see andWhereColumn()}, {@see orWhereColumn()}, {@see orderByColumn()});
 * the `*Raw` methods are an explicit escape hatch for SQL fragments the typed
 * helpers cannot express.
 *
 * The former `KEY_AND`/`KEY_OR` single-letter condition keys were intentionally
 * replaced by named `connector` entries; {@see getWhereConditions()} exposes
 * that internal shape and is not a compatibility surface.
 */
class QueryCriteria
{
    public const TYPE_SELECT = 'SELECT';
    public const TYPE_DELETE = 'DELETE';
    public const TYPE_UPDATE = 'UPDATE';
    public const TYPE_INSERT_SELECT = 'INSERT_SELECT';

    public const CONNECTOR_AND = 'AND';
    public const CONNECTOR_OR = 'OR';

    public const CONDITION_TYPE_COLUMN = 'column';
    public const CONDITION_TYPE_RAW = 'raw';
    public const CONDITION_TYPE_GROUP = 'group';

    public const PARAMETER_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    public const OPERATOR_EQUALS = '=';
    public const OPERATOR_NOT_EQUALS = '<>';
    public const OPERATOR_LESS_THAN = '<';
    public const OPERATOR_LESS_THAN_OR_EQUALS = '<=';
    public const OPERATOR_GREATER_THAN = '>';
    public const OPERATOR_GREATER_THAN_OR_EQUALS = '>=';
    public const OPERATOR_LIKE = 'LIKE';
    public const OPERATOR_IN = 'IN';
    public const OPERATOR_IS_NULL = 'IS NULL';
    public const OPERATOR_IS_NOT_NULL = 'IS NOT NULL';

    /** @var list<string> */
    public const COLUMN_OPERATORS = [
        self::OPERATOR_EQUALS,
        self::OPERATOR_NOT_EQUALS,
        self::OPERATOR_LESS_THAN,
        self::OPERATOR_LESS_THAN_OR_EQUALS,
        self::OPERATOR_GREATER_THAN,
        self::OPERATOR_GREATER_THAN_OR_EQUALS,
        self::OPERATOR_LIKE,
        self::OPERATOR_IN,
        self::OPERATOR_IS_NULL,
        self::OPERATOR_IS_NOT_NULL,
    ];

    public const ORDER_TYPE_COLUMN = 'column';
    public const ORDER_TYPE_RAW = 'raw';

    public const ORDER_ASC = 'ASC';
    public const ORDER_DESC = 'DESC';

    private string $type;
    private string $mainEntity;
    /**
     * Each entry names its connector (`AND`/`OR`) and condition type (`column`,
     * `raw`, or `group`). Groups nest another list of the same shape.
     *
     * @var list<array<string, mixed>>
     */
    private array $whereConditions = [];
    private array $parameters = [];
    /** @var list<string>|null Columns to assign for an UPDATE; null means every mapped column. */
    private ?array $updateFields = null;
    /** @var array{targetEntity: class-string, columns: list<string>}|null */
    private ?array $insertSelect = null;
    /** @var list<array{type: string, column?: string, expression?: string, direction: string}> */
    private array $orderBy = [];
    private ?int $offset = null;
    private ?int $limit = null;

    public function select(string $entityClass): static
    {
        $this->checkQueryTypeSet();
        $this->mainEntity = $entityClass;
        $this->type = self::TYPE_SELECT;
        return $this;
    }

    public function delete(string $entityClass): static
    {
        $this->checkQueryTypeSet();
        $this->mainEntity = $entityClass;
        $this->type = self::TYPE_DELETE;
        return $this;
    }

    public function update(string $entityClass): static
    {
        $this->checkQueryTypeSet();
        $this->mainEntity = $entityClass;
        $this->type = self::TYPE_UPDATE;
        return $this;
    }

    /**
     * Builds an INSERT ... SELECT with values supplied as parameters. The source
     * entity owns the WHERE conditions; the target entity owns the inserted
     * columns. This keeps conditional writes in the query builder rather than
     * in a service's hand-written SQL.
     *
     * @param list<string> $targetColumns Snake-case target entity columns.
     */
    public function insertSelect(
        string $targetEntityClass,
        array $targetColumns,
        string $sourceEntityClass,
    ): static {
        $this->checkQueryTypeSet();
        if ($targetColumns === []) {
            throw new InvalidStateException('An INSERT ... SELECT query needs at least one target column.');
        }
        $this->mainEntity = $sourceEntityClass;
        $this->type = self::TYPE_INSERT_SELECT;
        $this->insertSelect = [
            'targetEntity' => $targetEntityClass,
            'columns' => $targetColumns |> array_unique(...) |> array_values(...),
        ];
        return $this;
    }

    /**
     * Restricts an UPDATE to the supplied mapped columns. Omitting this method
     * retains the full-row update used by EntityService::update().
     *
     * @param list<string> $fields Snake-case entity columns.
     */
    public function updateFields(array $fields): static
    {
        if (!isset($this->type) || $this->type !== self::TYPE_UPDATE) {
            throw new InvalidStateException('Update fields can only be selected for an UPDATE query.');
        }
        if ($fields === []) {
            throw new InvalidStateException('An UPDATE query needs at least one field.');
        }
        $this->updateFields = $fields |> array_unique(...) |> array_values(...);
        return $this;
    }

    /**
     * Adds a typed column predicate. The column and operator are validated
     * against the main entity when the query is built.
     *
     * The parameter name is specified without the leading colon and should
     * match a key in {@see withParameters()}. It is ignored for the
     * `IS NULL` and `IS NOT NULL` operators.
     */
    public function andWhereColumn(string $column, string $operator, string $parameterName = ''): static
    {
        return $this->addColumnCondition(self::CONNECTOR_AND, $column, $operator, $parameterName);
    }

    /**
     * Adds a typed column predicate combined with `OR`.
     *
     * @see andWhereColumn()
     */
    public function orWhereColumn(string $column, string $operator, string $parameterName = ''): static
    {
        $this->assertNotFirstCondition('orWhereColumn');
        return $this->addColumnCondition(self::CONNECTOR_OR, $column, $operator, $parameterName);
    }

    /**
     * Adds a raw SQL fragment combined with `AND`.
     *
     * @internal Escape hatch for complex SQL (subqueries, collations, escape
     *           clauses, and parameter lists). Prefer andWhereColumn().
     */
    public function andWhereRaw(string $condition): static
    {
        $this->addRawCondition(self::CONNECTOR_AND, $condition);
        return $this;
    }

    /**
     * Adds a raw SQL fragment combined with `OR`.
     *
     * @internal Escape hatch for complex SQL. Prefer orWhereColumn().
     */
    public function orWhereRaw(string $condition): static
    {
        $this->assertNotFirstCondition('orWhereRaw');
        $this->addRawCondition(self::CONNECTOR_OR, $condition);
        return $this;
    }

    /**
     * Adds a nested condition group wrapped in parentheses and combined with
     * `AND`. The callback receives a fresh builder for the group's conditions.
     */
    public function andWhereGroup(callable $builder): static
    {
        return $this->addGroup(self::CONNECTOR_AND, $builder);
    }

    /**
     * Adds a nested condition group wrapped in parentheses and combined with
     * `OR`. The callback receives a fresh builder for the group's conditions.
     */
    public function orWhereGroup(callable $builder): static
    {
        $this->assertNotFirstCondition('orWhereGroup');
        return $this->addGroup(self::CONNECTOR_OR, $builder);
    }

    /**
     * Sets the parameters for this query, replacing any previously configured
     * parameters. Kept as the short spelling of {@see replaceParameters()}.
     *
     * @throws InvalidStateException When a parameter name or value is invalid.
     */
    public function withParameters(array $params): static
    {
        return $this->replaceParameters($params);
    }

    /**
     * Explicitly replaces every parameter configured for this query.
     *
     * Parameter names are identifiers without the leading colon, matching the
     * names used by typed column conditions. Values must be scalar or null so
     * they can be bound directly.
     *
     * @throws InvalidStateException When a parameter name or value is invalid.
     */
    public function replaceParameters(array $params): static
    {
        $this->validateParameters($params);
        $this->parameters = $params;
        return $this;
    }

    public function maxResults(int $resultCount): static
    {
        if ($resultCount < 0) {
            throw new InvalidStateException('Result limit must be zero or greater.');
        }
        $this->limit = $resultCount;
        return $this;
    }

    public function skipResults(int $skipCount): static
    {
        if ($skipCount < 0) {
            throw new InvalidStateException('Result offset must be zero or greater.');
        }
        $this->offset = $skipCount;
        return $this;
    }

    /**
     * Orders by an entity column. The column is validated against the main
     * entity when the query is built.
     */
    public function orderByColumn(string $column, string $direction = self::ORDER_ASC): static
    {
        $this->validateOrderDirection($direction);
        $this->orderBy[] = [
            'type' => self::ORDER_TYPE_COLUMN,
            'column' => $column,
            'direction' => $direction,
        ];
        return $this;
    }

    /**
     * Orders by a raw SQL expression.
     *
     * @internal Escape hatch for expressions such as `name COLLATE NOCASE` or
     *           `RANDOM()`. Prefer orderByColumn().
     */
    public function orderByRaw(string $expression, string $direction = self::ORDER_ASC): static
    {
        $this->validateOrderDirection($direction);
        $this->orderBy[] = [
            'type' => self::ORDER_TYPE_RAW,
            'expression' => $expression,
            'direction' => $direction,
        ];
        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    /** @return list<string>|null */
    public function getUpdateFields(): ?array
    {
        return $this->updateFields;
    }

    /** @return array{targetEntity: class-string, columns: list<string>}|null */
    public function getInsertSelect(): ?array
    {
        return $this->insertSelect;
    }

    public function getMainEntity(): string
    {
        return $this->mainEntity;
    }

    /** @return list<array<string, mixed>> */
    public function getWhereConditions(): array
    {
        return $this->whereConditions;
    }

    /** @return list<array{type: string, column?: string, expression?: string, direction: string}> */
    public function getOrderBy(): array
    {
        return $this->orderBy;
    }

    public function getParameters(): array
    {
        return $this->parameters;
    }

    public function getOffset(): ?int
    {
        return $this->offset;
    }

    public function getLimit(): ?int
    {
        return $this->limit;
    }

    private function addColumnCondition(
        string $connector,
        string $column,
        string $operator,
        string $parameterName,
    ): static {
        $this->whereConditions[] = [
            'connector' => $connector,
            'type' => self::CONDITION_TYPE_COLUMN,
            'column' => $column,
            'operator' => $operator
                |> trim(...)
                |> strtoupper(...),
            'parameter' => $parameterName,
        ];
        return $this;
    }

    private function addRawCondition(string $connector, string $condition): void
    {
        if (trim($condition) === '') {
            throw new InvalidStateException('A raw where condition must not be empty.');
        }
        $this->whereConditions[] = [
            'connector' => $connector,
            'type' => self::CONDITION_TYPE_RAW,
            'sql' => $condition,
        ];
    }

    private function addGroup(string $connector, callable $builder): static
    {
        $group = new self();
        $builder($group);
        if ($group->whereConditions === []) {
            throw new InvalidStateException('A where group must contain at least one condition.');
        }
        $this->whereConditions[] = [
            'connector' => $connector,
            'type' => self::CONDITION_TYPE_GROUP,
            'conditions' => $group->whereConditions,
        ];
        return $this;
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private function validateParameters(array $params): void
    {
        foreach ($params as $name => $value) {
            if (!is_string($name) || preg_match(self::PARAMETER_NAME_PATTERN, $name) !== 1) {
                $displayName = is_string($name) ? $name : (string)$name;
                throw new InvalidStateException(
                    "Invalid query parameter name: $displayName. Use an identifier without the leading colon."
                );
            }
            if (!is_scalar($value) && $value !== null) {
                throw new InvalidStateException("Query parameter $name must be scalar or null.");
            }
        }
    }

    private function assertNotFirstCondition(string $method): void
    {
        if (empty($this->whereConditions)) {
            throw new InvalidStateException(
                "Cannot use $method as the first where condition. Add an AND condition before it."
            );
        }
    }

    private function validateOrderDirection(string $direction): void
    {
        if (!in_array($direction, [self::ORDER_ASC, self::ORDER_DESC], true)) {
            throw new InvalidStateException("Invalid order direction: $direction");
        }
    }

    private function checkQueryTypeSet(): void
    {
        if (isset($this->type)) {
            throw new InvalidStateException("Query type is already set to: {$this->type}");
        }
    }
}

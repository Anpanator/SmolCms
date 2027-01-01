<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Persistence\ApiKeyEntity;
use SmolCms\Data\Persistence\AuditLogEntity;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Persistence\ImageTagEntity;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Data\Persistence\TagApprovalEntity;
use SmolCms\Data\Persistence\TagCategoryEntity;
use SmolCms\Data\Persistence\TagEntity;
use SmolCms\Data\Persistence\TagSuggestionEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Persistence\UserTagUsageEntity;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\QueryCriteria;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class QueryBuilderTest extends SimpleTestCase
{
    private QueryBuilder $queryBuilder;

    #[Mock(EntityAttributeProcessor::class)]
    private EntityAttributeProcessor|MockObject $entityAttributeProcessor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->queryBuilder = new QueryBuilder($this->entityAttributeProcessor);
        $this->entityAttributeProcessor
            ->method('getEntityTableName')
            ->willReturn('test_table');
        $this->entityAttributeProcessor
            ->method('getEntityColumns')
            ->willReturnMap([
                [TestEntity::class, ['id', 'test_field']],
            ])
            ->seal();
    }

    public function testBuildQuery_successWithSelectQueryCriteria(): void
    {
        $expectedQuery = 'select id, test_field from test_table where 1 and id = :id limit 200 offset 33';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->skipResults(33)
            ->maxResults(200);

        $result = $this->queryBuilder->buildQuery($queryCriteria);
        self::assertSame($expectedQuery, strtolower($result));
    }

    public function testBuildQuery_successWithSelectQueryCriteriaMultipleConditions(): void
    {
        $expectedQuery = 'select id, test_field from test_table where 1 and id > :id or id < :id limit 111 offset 22';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_GREATER_THAN, 'id')
            ->orWhereColumn('id', QueryCriteria::OPERATOR_LESS_THAN, 'id')
            ->skipResults(22)
            ->maxResults(111);

        $result = $this->queryBuilder->buildQuery($queryCriteria);
        self::assertSame($expectedQuery, strtolower($result));
    }

    public function testBuildInsertQuery_success()
    {
        $expectedQuery = 'insert into test_table (id, test_field) values (:id, :test_field)';
        $resultQuery = $this->queryBuilder->buildInsertQuery(TestEntity::class);
        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testInsertAndUpdateQueriesNameEveryMappedEntityColumn(): void
    {
        $entityAttributeProcessor = new EntityAttributeProcessor(new CaseConverter());
        $queryBuilder = new QueryBuilder($entityAttributeProcessor);
        $entityClasses = $this->persistedEntityClasses();
        self::assertNotSame([], $entityClasses);

        foreach ($entityClasses as $entityClass) {
            $columns = $entityAttributeProcessor->getEntityColumns($entityClass);
            $tableName = $entityAttributeProcessor->getEntityTableName($entityClass);
            self::assertNotSame([], $columns, "No mapped columns for $entityClass");

            $placeholders = array_map(
                static fn(string $column): string => ":$column",
                $columns,
            );
            self::assertSame(
                'insert into ' . $tableName . ' (' . implode(', ', $columns) . ') values ('
                    . implode(', ', $placeholders) . ')',
                strtolower($queryBuilder->buildInsertQuery($entityClass)),
                "INSERT must name and bind every mapped column of $entityClass",
            );

            $criteria = new QueryCriteria();
            $criteria->update($entityClass);
            $assignments = array_map(
                static fn(string $column): string => "$column = :$column",
                $columns,
            );
            self::assertSame(
                'update ' . $tableName . ' set ' . implode(',', $assignments),
                strtolower($queryBuilder->buildQuery($criteria)),
                "UPDATE must name and bind every mapped column of $entityClass",
            );
        }
    }

    public function testUpdateCanSelectOnlyTheChangedFields(): void
    {
        $criteria = new QueryCriteria();
        $criteria->update(TestEntity::class)
            ->updateFields(['test_field'])
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id');

        self::assertSame(
            'update test_table set test_field = :test_field where 1 and id = :id',
            strtolower($this->queryBuilder->buildQuery($criteria)),
        );
    }

    public function testInsertSelectBuildsAConditionalInsert(): void
    {
        $criteria = new QueryCriteria();
        $criteria->insertSelect(TestEntity::class, ['test_field'], TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'expected_id')
            ->withParameters(['test_field' => 'value', 'expected_id' => 1]);

        self::assertSame(
            'insert into test_table (test_field) select :test_field from test_table where 1 and id = :expected_id',
            strtolower($this->queryBuilder->buildQuery($criteria)),
        );
    }

    public function testBuildDeleteQuery_successWithWhere(): void
    {
        $expectedQuery = 'delete from test_table where 1 and id = :id';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->delete(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id');

        $resultQuery = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildSelectQuery_successWithoutWhereClause(): void
    {
        $expectedQuery = 'select id, test_field from test_table';
        $queryCriteria = new QueryCriteria();
        $queryCriteria->select(TestEntity::class);

        $resultQuery = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildSelectQuery_successWithOrderByColumn(): void
    {
        $expectedQuery = 'select id, test_field from test_table where 1 and id = :id order by test_field desc';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->orderByColumn('test_field', QueryCriteria::ORDER_DESC);

        $resultQuery = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildSelectQuery_successWithOrderByRaw(): void
    {
        $expectedQuery = 'select id, test_field from test_table order by test_field collate nocase asc';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->orderByRaw('test_field COLLATE NOCASE');

        $resultQuery = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildSelectQuery_successWithOrderByAndLimit(): void
    {
        $expectedQuery = 'select id, test_field from test_table order by test_field asc limit 10';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->orderByColumn('test_field')
            ->maxResults(10);

        $resultQuery = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildSelectQuery_ignoresOrderByForNonSelectQueries(): void
    {
        $expectedQuery = 'delete from test_table where 1 and id = :id';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->delete(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->orderByColumn('test_field');

        $resultQuery = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildSelectQuery_preservesZeroLimit(): void
    {
        $expectedQuery = 'select id, test_field from test_table limit 0';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->maxResults(0);

        $resultQuery = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildSelectQuery_emitsOffsetWithoutLimitAsMinusOne(): void
    {
        $expectedQuery = 'select id, test_field from test_table order by test_field asc limit -1 offset 2';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->orderByColumn('test_field')
            ->skipResults(2);

        $resultQuery = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
        self::assertStringNotContainsString((string)PHP_INT_MAX, $resultQuery);
    }

    public function testBuildSelectQuery_includesExplicitZeroOffset(): void
    {
        $expectedQuery = 'select id, test_field from test_table limit 10 offset 0';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->maxResults(10)
            ->skipResults(0);

        $resultQuery = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testOffsetOnlyQueryExecutesAgainstSqlite(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE test_table (id INTEGER PRIMARY KEY, test_field TEXT NOT NULL)');
        $pdo->exec("INSERT INTO test_table (id, test_field) VALUES (1, 'a'), (2, 'b'), (3, 'c')");

        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->orderByColumn('id')
            ->skipResults(1);

        self::assertSame([2, 3], $this->fetchIds($pdo, $queryCriteria));
    }

    public function testBuildUpdateQuery_success(): void
    {
        $expectedQuery = 'update test_table set id = :id,test_field = :test_field';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->update(TestEntity::class);
        $resultQuery = $this->queryBuilder->buildQuery($queryCriteria);
        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildUpdateQuery_successWithWhere(): void
    {
        $expectedQuery = 'update test_table set id = :id,test_field = :test_field where 1 and id = :id';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->update(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id');
        $resultQuery = $this->queryBuilder->buildQuery($queryCriteria);
        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildCountQuery_successWithoutWhere(): void
    {
        $expectedQuery = 'select count(*) from test_table';
        $queryCriteria = new QueryCriteria();
        $queryCriteria->select(TestEntity::class);

        $resultQuery = $this->queryBuilder->buildCountQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildCountQuery_successWithWhere(): void
    {
        $expectedQuery = 'select count(*) from test_table where 1 and id = :id or id < :id';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->orWhereColumn('id', QueryCriteria::OPERATOR_LESS_THAN, 'id');

        $resultQuery = $this->queryBuilder->buildCountQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildCountQuery_ignoresLimitOffsetAndOrdering(): void
    {
        $expectedQuery = 'select count(*) from test_table where 1 and id = :id';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->orderByColumn('test_field')
            ->skipResults(40)
            ->maxResults(10);

        $resultQuery = $this->queryBuilder->buildCountQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($resultQuery));
    }

    public function testBuildCountQuery_rejectsNonSelectCriteria(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->delete(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id');

        $this->expectException(InvalidStateException::class);
        $this->queryBuilder->buildCountQuery($queryCriteria);
    }

    public function testBuildQuery_rendersTypedNullAndInConditions(): void
    {
        $expectedQuery = 'select id, test_field from test_table where 1 '
            . 'and id in (:id) and test_field is not null and id is null';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_IN, 'id')
            ->andWhereColumn('test_field', QueryCriteria::OPERATOR_IS_NOT_NULL)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_IS_NULL);

        $result = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($result));
    }

    public function testBuildQuery_rendersTypedInCondition(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereIn('id', [1, 2], 'ids');

        $result = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame(
            'select id, test_field from test_table where 1 and id in (:ids_0, :ids_1)',
            strtolower($result),
        );
        self::assertSame(['ids_0' => 1, 'ids_1' => 2], $queryCriteria->getParameters());
    }

    public function testBuildQuery_rendersOrInConditionInsideGroup(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $group->andWhereIn('test_field', ['a', 'b'], 'fields');
            });

        $result = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame(
            'select id, test_field from test_table where 1 and id = :id '
            . 'and (test_field in (:fields_0, :fields_1))',
            strtolower($result),
        );
    }

    public function testBuildQuery_rendersRawInFragmentWithGeneratedPlaceholders(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria->select(TestEntity::class);
        $placeholders = $queryCriteria->addInListParameters('tags', ['a', 'b']);
        $queryCriteria->andWhereRaw('test_field IN (' . $placeholders . ')');

        $result = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame(
            'select id, test_field from test_table where 1 and test_field in (:tags_0, :tags_1)',
            strtolower($result),
        );
    }

    public function testBuildQuery_rejectsUnknownColumnInInCondition(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereIn('missing_column', [1], 'ids');

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Unknown column missing_column');
        $this->queryBuilder->buildQuery($queryCriteria);
    }

    public function testInConditionExecutesAgainstSqlite(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE test_table (id INTEGER PRIMARY KEY, test_field TEXT NOT NULL)');
        $pdo->exec("INSERT INTO test_table (id, test_field) VALUES (1, 'a'), (2, 'b'), (3, 'c')");

        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereIn('id', [3, 1], 'ids')
            ->orderByColumn('id');

        self::assertSame([1, 3], $this->fetchIds($pdo, $queryCriteria));
    }

    public function testBuildQuery_rendersEverySupportedComparisonOperator(): void
    {
        $operators = [
            QueryCriteria::OPERATOR_EQUALS,
            QueryCriteria::OPERATOR_NOT_EQUALS,
            QueryCriteria::OPERATOR_LESS_THAN,
            QueryCriteria::OPERATOR_LESS_THAN_OR_EQUALS,
            QueryCriteria::OPERATOR_GREATER_THAN,
            QueryCriteria::OPERATOR_GREATER_THAN_OR_EQUALS,
            QueryCriteria::OPERATOR_LIKE,
        ];

        foreach ($operators as $operator) {
            $queryCriteria = new QueryCriteria();
            $queryCriteria
                ->select(TestEntity::class)
                ->andWhereColumn('test_field', $operator, 'value');

            $result = $this->queryBuilder->buildQuery($queryCriteria);

            self::assertSame(
                'select id, test_field from test_table where 1 and test_field '
                . strtolower($operator) . ' :value',
                strtolower($result),
            );
        }
    }

    public function testBuildQuery_rendersRawWhereFragment(): void
    {
        $expectedQuery = 'select id, test_field from test_table where 1 and id = :id or id = :id';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereRaw('id = :id')
            ->orWhereRaw('id = :id');

        $result = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($result));
    }

    public function testWhereGroup_wrapsOrConditionsInParentheses(): void
    {
        $expectedQuery = 'select id, test_field from test_table where 1 '
            . 'and id = :id and (test_field = :field_a or test_field = :field_b)';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $group
                    ->andWhereColumn('test_field', QueryCriteria::OPERATOR_EQUALS, 'field_a')
                    ->orWhereColumn('test_field', QueryCriteria::OPERATOR_EQUALS, 'field_b');
            });

        $result = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($result));
    }

    public function testWhereGroup_nestedGroupRendersRecursively(): void
    {
        $expectedQuery = 'select id, test_field from test_table where 1 '
            . 'and id = :id or (test_field = :field_a and (id = :inner_id or test_field = :inner_field))';
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->orWhereGroup(static function (QueryCriteria $group): void {
                $group
                    ->andWhereColumn('test_field', QueryCriteria::OPERATOR_EQUALS, 'field_a')
                    ->andWhereGroup(static function (QueryCriteria $nested): void {
                        $nested
                            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'inner_id')
                            ->orWhereColumn('test_field', QueryCriteria::OPERATOR_EQUALS, 'inner_field');
                    });
            });

        $result = $this->queryBuilder->buildQuery($queryCriteria);

        self::assertSame($expectedQuery, strtolower($result));
    }

    public function testWhereGroup_changesSemanticsWhenCombinedWithAnd(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE test_table (id INTEGER PRIMARY KEY, test_field TEXT NOT NULL)');
        $pdo->exec("INSERT INTO test_table (id, test_field) VALUES (1, 'x'), (2, 'y'), (3, 'z')");

        $grouped = new QueryCriteria();
        $grouped
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $group
                    ->andWhereColumn('test_field', QueryCriteria::OPERATOR_EQUALS, 'field_a')
                    ->orWhereColumn('test_field', QueryCriteria::OPERATOR_EQUALS, 'field_b');
            })
            ->orderByColumn('id')
            ->withParameters(['id' => 1, 'field_a' => 'x', 'field_b' => 'y']);

        // Without parentheses SQL would evaluate this as
        // `(id = 1 AND test_field = 'x') OR test_field = 'y'` and match rows 1 and 2.
        $flat = new QueryCriteria();
        $flat
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('test_field', QueryCriteria::OPERATOR_EQUALS, 'field_a')
            ->orWhereColumn('test_field', QueryCriteria::OPERATOR_EQUALS, 'field_b')
            ->orderByColumn('id')
            ->withParameters(['id' => 1, 'field_a' => 'x', 'field_b' => 'y']);

        self::assertSame([1], $this->fetchIds($pdo, $grouped));
        self::assertSame([1, 2], $this->fetchIds($pdo, $flat));
    }

    public function testBuildQuery_rejectsUnknownColumn(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('missing_column', QueryCriteria::OPERATOR_EQUALS, 'missing');

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Unknown column missing_column');
        $this->queryBuilder->buildQuery($queryCriteria);
    }

    public function testBuildQuery_rejectsUnknownOperator(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('id', 'BETWEEN', 'id');

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Unsupported query operator: BETWEEN');
        $this->queryBuilder->buildQuery($queryCriteria);
    }

    public function testBuildQuery_rejectsInvalidParameterName(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id; DROP TABLE test_table');

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Invalid query parameter name');
        $this->queryBuilder->buildQuery($queryCriteria);
    }

    public function testBuildQuery_rejectsUnknownOrderColumn(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(TestEntity::class)
            ->orderByColumn('missing_column');

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Unknown column missing_column');
        $this->queryBuilder->buildQuery($queryCriteria);
    }

    public function testOrderByColumn_everyEntityColumnBuildsAValidQuery(): void
    {
        $entityAttributeProcessor = new EntityAttributeProcessor(new CaseConverter());
        $queryBuilder = new QueryBuilder($entityAttributeProcessor);
        $entityClasses = [
            ApiKeyEntity::class,
            AuditLogEntity::class,
            ImageEntity::class,
            ImageTagEntity::class,
            SessionEntity::class,
            TagApprovalEntity::class,
            TagCategoryEntity::class,
            TagEntity::class,
            TagSuggestionEntity::class,
            UserEntity::class,
            UserTagUsageEntity::class,
        ];

        foreach ($entityClasses as $entityClass) {
            $columns = $entityAttributeProcessor->getEntityColumns($entityClass);
            self::assertNotSame([], $columns, "No columns found for $entityClass");

            foreach ($columns as $column) {
                $queryCriteria = new QueryCriteria();
                $queryCriteria
                    ->select($entityClass)
                    ->orderByColumn($column);

                $expected = 'select ' . implode(', ', $columns)
                    . ' from ' . $entityAttributeProcessor->getEntityTableName($entityClass)
                    . ' order by ' . $column . ' asc';
                self::assertSame(
                    $expected,
                    strtolower($queryBuilder->buildQuery($queryCriteria)),
                    "Invalid order query for $entityClass::$column",
                );
            }
        }
    }

    /**
     * Discovers every persisted entity so a new entity cannot silently escape
     * the column-coverage checks.
     *
     * @return list<class-string>
     */
    private function persistedEntityClasses(): array
    {
        $entityClasses = [];
        foreach (glob(ROOT_DIR . '/src/Data/Persistence/*Entity.php') ?: [] as $file) {
            $entityClasses[] = 'SmolCms\\Data\\Persistence\\' . basename($file, '.php');
        }
        sort($entityClasses);
        return $entityClasses;
    }

    /**
     * @return list<int>
     */
    private function fetchIds(PDO $pdo, QueryCriteria $queryCriteria): array
    {
        $statement = $pdo->prepare($this->queryBuilder->buildQuery($queryCriteria));
        foreach ($queryCriteria->getParameters() as $name => $value) {
            $statement->bindValue(":$name", $value);
        }
        $statement->execute();
        return $statement->fetchAll(PDO::FETCH_COLUMN)
            |> array_map(intval(...), ?);
    }
}

class TestEntity
{
    public function __construct(
        private int $id,
        private string $testField,
    )
    {
    }
}

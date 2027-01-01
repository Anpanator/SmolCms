<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\DB\QueryCriteria;
use SmolCms\TestUtils\SimpleTestCase;

class QueryCriteriaTest extends SimpleTestCase
{
    public function testSelect_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $result = $queryCriteria->select(QueryCriteriaTestEntity::class);

        self::assertSame($result, $queryCriteria);
        self::assertSame(QueryCriteria::TYPE_SELECT, $queryCriteria->getType());
        self::assertSame(QueryCriteriaTestEntity::class, $queryCriteria->getMainEntity());
    }

    public function testDelete_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $result = $queryCriteria->delete(QueryCriteriaTestEntity::class);

        self::assertSame($result, $queryCriteria);
        self::assertSame(QueryCriteria::TYPE_DELETE, $queryCriteria->getType());
        self::assertSame(QueryCriteriaTestEntity::class, $queryCriteria->getMainEntity());
    }

    public function testUpdate_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $result = $queryCriteria->update(QueryCriteriaTestEntity::class);

        self::assertSame($result, $queryCriteria);
        self::assertSame(QueryCriteria::TYPE_UPDATE, $queryCriteria->getType());
        self::assertSame(QueryCriteriaTestEntity::class, $queryCriteria->getMainEntity());
    }

    public function testSelect_typeAlreadySet_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Query type is already set to: SELECT');
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->select(OtherQueryCriteriaTestEntity::class);
    }

    public function testEverySecondTypeSelection_throwsInvalidStateException(): void
    {
        foreach (['select', 'delete', 'update'] as $method) {
            $queryCriteria = new QueryCriteria();
            $queryCriteria->{$method}(QueryCriteriaTestEntity::class);

            try {
                $queryCriteria->{$method}(OtherQueryCriteriaTestEntity::class);
                self::fail("Expected a second $method() call to be rejected.");
            } catch (InvalidStateException $exception) {
                self::assertStringContainsString('Query type is already set to', $exception->getMessage());
            }
        }
    }

    public function testAndWhereColumn_storesTypedShape(): void
    {
        $queryCriteria = new QueryCriteria();
        $result = $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id');

        self::assertSame($result, $queryCriteria);
        self::assertSame(
            [[
                'connector' => QueryCriteria::CONNECTOR_AND,
                'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                'column' => 'id',
                'operator' => QueryCriteria::OPERATOR_EQUALS,
                'parameter' => 'id',
            ]],
            $queryCriteria->getWhereConditions()
        );
    }

    public function testAndWhereColumn_normalizesOperatorCase(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereColumn('name', 'like', 'name');

        self::assertSame(
            [[
                'connector' => QueryCriteria::CONNECTOR_AND,
                'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                'column' => 'name',
                'operator' => QueryCriteria::OPERATOR_LIKE,
                'parameter' => 'name',
            ]],
            $queryCriteria->getWhereConditions()
        );
    }

    public function testAndWhereColumn_nullOperator_doesNotNeedParameter(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereColumn('deleted_at', QueryCriteria::OPERATOR_IS_NULL);

        self::assertSame(
            [[
                'connector' => QueryCriteria::CONNECTOR_AND,
                'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                'column' => 'deleted_at',
                'operator' => QueryCriteria::OPERATOR_IS_NULL,
                'parameter' => '',
            ]],
            $queryCriteria->getWhereConditions()
        );
    }

    public function testAndWhereRaw_storesRawShape(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereRaw('id = :id');

        self::assertSame(
            [[
                'connector' => QueryCriteria::CONNECTOR_AND,
                'type' => QueryCriteria::CONDITION_TYPE_RAW,
                'sql' => 'id = :id',
            ]],
            $queryCriteria->getWhereConditions()
        );
    }

    public function testAndWhereRaw_emptyCondition_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('A raw where condition must not be empty.');

        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereRaw('   ');
    }

    public function testOrWhereColumn_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->orWhereColumn('name', QueryCriteria::OPERATOR_EQUALS, 'name');

        self::assertSame(
            [
                [
                    'connector' => QueryCriteria::CONNECTOR_AND,
                    'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                    'column' => 'id',
                    'operator' => QueryCriteria::OPERATOR_EQUALS,
                    'parameter' => 'id',
                ],
                [
                    'connector' => QueryCriteria::CONNECTOR_OR,
                    'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                    'column' => 'name',
                    'operator' => QueryCriteria::OPERATOR_EQUALS,
                    'parameter' => 'name',
                ],
            ],
            $queryCriteria->getWhereConditions()
        );
    }

    public function testAndWhereGroup_storesNestedConditions(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $group->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
                    ->orWhereRaw('name = :name');
            });

        self::assertSame(
            [[
                'connector' => QueryCriteria::CONNECTOR_AND,
                'type' => QueryCriteria::CONDITION_TYPE_GROUP,
                'conditions' => [
                    [
                        'connector' => QueryCriteria::CONNECTOR_AND,
                        'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                        'column' => 'id',
                        'operator' => QueryCriteria::OPERATOR_EQUALS,
                        'parameter' => 'id',
                    ],
                    [
                        'connector' => QueryCriteria::CONNECTOR_OR,
                        'type' => QueryCriteria::CONDITION_TYPE_RAW,
                        'sql' => 'name = :name',
                    ],
                ],
            ]],
            $queryCriteria->getWhereConditions()
        );
    }

    public function testAndWhereGroup_nestedGroups_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $group
                    ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
                    ->orWhereGroup(static function (QueryCriteria $nested): void {
                        $nested->andWhereColumn('name', QueryCriteria::OPERATOR_EQUALS, 'name');
                    });
            });

        $conditions = $queryCriteria->getWhereConditions();
        self::assertCount(1, $conditions);
        self::assertSame(QueryCriteria::CONDITION_TYPE_GROUP, $conditions[0]['type']);
        self::assertCount(2, $conditions[0]['conditions']);
    }

    public function testWhereGroup_emptyGroup_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('A where group must contain at least one condition.');

        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereGroup(static function (QueryCriteria $group): void {
            });
    }

    public function testOrWhereColumn_firstCondition_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains(
            'Cannot use orWhereColumn as the first where condition. Add an AND condition before it.'
        );
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->orWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id');
    }

    public function testOrWhereRaw_firstCondition_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Cannot use orWhereRaw as the first where condition.');

        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->orWhereRaw('id = :id');
    }

    public function testOrWhereGroup_firstCondition_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Cannot use orWhereGroup as the first where condition.');

        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->orWhereGroup(static function (QueryCriteria $group): void {
                $group->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id');
            });
    }

    public function testWithParameters_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $result = $queryCriteria->withParameters(['id' => 1]);

        self::assertSame($result, $queryCriteria);
        self::assertSame(['id' => 1], $queryCriteria->getParameters());
    }

    public function testWithParameters_overwritesPrevious_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria->withParameters(['id' => 1]);
        $queryCriteria->withParameters(['name' => 'test']);

        self::assertSame(['name' => 'test'], $queryCriteria->getParameters());
    }

    public function testReplaceParameters_overwritesPrevious_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria->replaceParameters(['id' => 1]);
        $queryCriteria->replaceParameters(['name' => 'test']);

        self::assertSame(['name' => 'test'], $queryCriteria->getParameters());
    }

    public function testWithParameters_invalidName_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Invalid query parameter name: :id');

        $queryCriteria = new QueryCriteria();
        $queryCriteria->withParameters([':id' => 1]);
    }

    public function testWithParameters_nonScalarValue_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Query parameter ids must be scalar or null.');

        $queryCriteria = new QueryCriteria();
        $queryCriteria->withParameters(['ids' => [1, 2]]);
    }

    public function testMaxResults_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $result = $queryCriteria->maxResults(10);

        self::assertSame($result, $queryCriteria);
        self::assertSame(10, $queryCriteria->getLimit());
    }

    public function testSkipResults_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $result = $queryCriteria->skipResults(5);

        self::assertSame($result, $queryCriteria);
        self::assertSame(5, $queryCriteria->getOffset());
    }

    public function testMaxResults_negative_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Result limit must be zero or greater.');

        $queryCriteria = new QueryCriteria();
        $queryCriteria->maxResults(-1);
    }

    public function testSkipResults_negative_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Result offset must be zero or greater.');

        $queryCriteria = new QueryCriteria();
        $queryCriteria->skipResults(-1);
    }

    public function testOrderByColumn_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $result = $queryCriteria->orderByColumn('upload_date');

        self::assertSame($result, $queryCriteria);
        self::assertSame(
            [[
                'type' => QueryCriteria::ORDER_TYPE_COLUMN,
                'column' => 'upload_date',
                'direction' => QueryCriteria::ORDER_ASC,
            ]],
            $queryCriteria->getOrderBy()
        );
    }

    public function testOrderByColumn_descending_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria->orderByColumn('upload_date', QueryCriteria::ORDER_DESC);

        self::assertSame(
            [[
                'type' => QueryCriteria::ORDER_TYPE_COLUMN,
                'column' => 'upload_date',
                'direction' => QueryCriteria::ORDER_DESC,
            ]],
            $queryCriteria->getOrderBy()
        );
    }

    public function testOrderByRaw_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria->orderByRaw('name COLLATE NOCASE');

        self::assertSame(
            [[
                'type' => QueryCriteria::ORDER_TYPE_RAW,
                'expression' => 'name COLLATE NOCASE',
                'direction' => QueryCriteria::ORDER_ASC,
            ]],
            $queryCriteria->getOrderBy()
        );
    }

    public function testOrderBy_multipleFields_success(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->orderByColumn('upload_date')
            ->orderByRaw('name COLLATE NOCASE')
            ->orderByColumn('id', QueryCriteria::ORDER_DESC);

        self::assertSame(
            [
                [
                    'type' => QueryCriteria::ORDER_TYPE_COLUMN,
                    'column' => 'upload_date',
                    'direction' => QueryCriteria::ORDER_ASC,
                ],
                [
                    'type' => QueryCriteria::ORDER_TYPE_RAW,
                    'expression' => 'name COLLATE NOCASE',
                    'direction' => QueryCriteria::ORDER_ASC,
                ],
                [
                    'type' => QueryCriteria::ORDER_TYPE_COLUMN,
                    'column' => 'id',
                    'direction' => QueryCriteria::ORDER_DESC,
                ],
            ],
            $queryCriteria->getOrderBy()
        );
    }

    public function testOrderByColumn_invalidDirection_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Invalid order direction: sideways');

        $queryCriteria = new QueryCriteria();
        $queryCriteria->orderByColumn('upload_date', 'sideways');
    }

    public function testOrderByRaw_invalidDirection_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Invalid order direction: sideways');

        $queryCriteria = new QueryCriteria();
        $queryCriteria->orderByRaw('name COLLATE NOCASE', 'sideways');
    }

    public function testAndWhereIn_storesTypedConditionAndParameters(): void
    {
        $queryCriteria = new QueryCriteria();
        $result = $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereIn('id', [1, 2], 'ids');

        self::assertSame($result, $queryCriteria);
        self::assertSame(
            [[
                'connector' => QueryCriteria::CONNECTOR_AND,
                'type' => QueryCriteria::CONDITION_TYPE_IN,
                'column' => 'id',
                'parameters' => ['ids_0', 'ids_1'],
            ]],
            $queryCriteria->getWhereConditions()
        );
        self::assertSame(['ids_0' => 1, 'ids_1' => 2], $queryCriteria->getParameters());
    }

    public function testAndWhereIn_preservesParameterBindingTypes(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereIn('id', [7, '7', true, false, 1.5, null], 'values');

        self::assertSame(
            [
                'values_0' => 7,
                'values_1' => '7',
                'values_2' => true,
                'values_3' => false,
                'values_4' => 1.5,
                'values_5' => null,
            ],
            $queryCriteria->getParameters()
        );
    }

    public function testAndWhereIn_acceptsMaxListSize(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereIn('id', range(0, QueryCriteria::MAX_IN_LIST_SIZE - 1), 'ids');

        self::assertCount(QueryCriteria::MAX_IN_LIST_SIZE, $queryCriteria->getParameters());
    }

    public function testAndWhereIn_emptyList_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('An IN condition needs at least one value.');

        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereIn('id', [], 'ids');
    }

    public function testAndWhereIn_oversizedList_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains(
            'An IN condition supports at most ' . QueryCriteria::MAX_IN_LIST_SIZE . ' values'
        );

        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereIn('id', range(0, QueryCriteria::MAX_IN_LIST_SIZE), 'ids');
    }

    public function testAndWhereIn_invalidPrefix_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Invalid query parameter prefix: bad-prefix');

        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereIn('id', [1], 'bad-prefix');
    }

    public function testAndWhereIn_duplicatePrefix_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Duplicate query parameter name: ids_0');

        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereIn('id', [1], 'ids')
            ->andWhereIn('test_field', ['value'], 'ids');
    }

    public function testAndWhereIn_inGroup_propagatesGeneratedParameters(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $group->andWhereIn('id', [1, 2], 'group_ids');
            });

        self::assertSame(['group_ids_0' => 1, 'group_ids_1' => 2], $queryCriteria->getParameters());
    }

    public function testWithParameters_keepsInListParametersAndRejectsCollisions(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereIn('id', [1], 'ids')
            ->withParameters(['name' => 'test']);

        self::assertSame(['name' => 'test', 'ids_0' => 1], $queryCriteria->getParameters());

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Duplicate query parameter name: ids_0');
        $queryCriteria->withParameters(['ids_0' => 2]);
    }

    public function testAddInListParameters_returnsPlaceholdersAndRegistersParameters(): void
    {
        $queryCriteria = new QueryCriteria();
        $placeholders = $queryCriteria->addInListParameters('tags', ['alpha', 'beta']);

        self::assertSame(':tags_0, :tags_1', $placeholders);
        self::assertSame(['tags_0' => 'alpha', 'tags_1' => 'beta'], $queryCriteria->getParameters());
    }

    public function testAddInListParameters_inGroup_propagatesParameters(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $placeholders = $group->addInListParameters('inner', [3, 4]);
                $group->andWhereRaw('id IN (' . $placeholders . ')');
            });

        self::assertSame(['inner_0' => 3, 'inner_1' => 4], $queryCriteria->getParameters());
    }

    public function testOrWhereIn_firstCondition_throwsException(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Cannot use orWhereIn as the first where condition.');

        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->orWhereIn('id', [1], 'ids');
    }

    public function testDefaults_areNull(): void
    {
        $queryCriteria = new QueryCriteria();
        $queryCriteria->select(QueryCriteriaTestEntity::class);

        self::assertNull($queryCriteria->getOffset());
        self::assertNull($queryCriteria->getLimit());
        self::assertSame([], $queryCriteria->getWhereConditions());
        self::assertSame([], $queryCriteria->getOrderBy());
        self::assertSame([], $queryCriteria->getParameters());
    }
}

class QueryCriteriaTestEntity
{
}

class OtherQueryCriteriaTestEntity
{
}

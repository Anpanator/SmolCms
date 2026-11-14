<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use RuntimeException;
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
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Query type is already set to: SELECT');
        $queryCriteria = new QueryCriteria();
        $queryCriteria
            ->select(QueryCriteriaTestEntity::class)
            ->select(OtherQueryCriteriaTestEntity::class);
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
                QueryCriteria::KEY_AND => [
                    'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                    'column' => 'id',
                    'operator' => QueryCriteria::OPERATOR_EQUALS,
                    'parameter' => 'id',
                ],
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
                QueryCriteria::KEY_AND => [
                    'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                    'column' => 'name',
                    'operator' => QueryCriteria::OPERATOR_LIKE,
                    'parameter' => 'name',
                ],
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
                QueryCriteria::KEY_AND => [
                    'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                    'column' => 'deleted_at',
                    'operator' => QueryCriteria::OPERATOR_IS_NULL,
                    'parameter' => '',
                ],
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
            [[QueryCriteria::KEY_AND => 'id = :id']],
            $queryCriteria->getWhereConditions()
        );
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
                    QueryCriteria::KEY_AND => [
                        'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                        'column' => 'id',
                        'operator' => QueryCriteria::OPERATOR_EQUALS,
                        'parameter' => 'id',
                    ],
                ],
                [
                    QueryCriteria::KEY_OR => [
                        'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                        'column' => 'name',
                        'operator' => QueryCriteria::OPERATOR_EQUALS,
                        'parameter' => 'name',
                    ],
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
                QueryCriteria::KEY_AND => [
                    'type' => QueryCriteria::CONDITION_TYPE_GROUP,
                    'conditions' => [
                        [
                            QueryCriteria::KEY_AND => [
                                'type' => QueryCriteria::CONDITION_TYPE_COLUMN,
                                'column' => 'id',
                                'operator' => QueryCriteria::OPERATOR_EQUALS,
                                'parameter' => 'id',
                            ],
                        ],
                        [QueryCriteria::KEY_OR => 'name = :name'],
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
        self::assertSame(QueryCriteria::CONDITION_TYPE_GROUP, $conditions[0][QueryCriteria::KEY_AND]['type']);
        self::assertCount(2, $conditions[0][QueryCriteria::KEY_AND]['conditions']);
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

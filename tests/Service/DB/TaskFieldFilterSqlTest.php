<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use SmolCms\Data\Persistence\TaskEntity;
use SmolCms\Service\DB\QueryCriteria;
use SmolCms\Service\DB\TaskFieldFilterSql;
use SmolCms\TestUtils\SimpleTestCase;

class TaskFieldFilterSqlTest extends SimpleTestCase
{
    public function testAddConditionsBuildsTypeSpecificPredicatesAndParameters(): void
    {
        $criteria = (new QueryCriteria())->select(TaskEntity::class);
        $parameters = ['existing' => 'keep'];

        TaskFieldFilterSql::addConditions(
            $criteria,
            $parameters,
            [
                ['fieldId' => 5, 'fieldType' => 'text', 'value' => 'Needle'],
                ['fieldId' => 6, 'fieldType' => 'number', 'value' => '5.0'],
                ['fieldId' => 7, 'fieldType' => 'select', 'value' => 'High'],
            ],
            'search_field',
            'task.id',
        );

        self::assertSame(
            [
                'existing' => 'keep',
                'search_field_id_0' => 5,
                'search_field_value_0' => '%needle%',
                'search_field_id_1' => 6,
                'search_field_value_1' => '5.0',
                'search_field_id_2' => 7,
                'search_field_value_2' => 'High',
            ],
            $parameters,
        );
        self::assertSame(
            [
                [
                    'connector' => QueryCriteria::CONNECTOR_AND,
                    'type' => QueryCriteria::CONDITION_TYPE_RAW,
                    'sql' => 'EXISTS (SELECT 1 FROM task_field_value search_field_0'
                        . ' WHERE search_field_0.task_id = task.id'
                        . ' AND search_field_0.field_id = :search_field_id_0'
                        . ' AND smolcms_unicode_fold(search_field_0.value)'
                        . " LIKE :search_field_value_0 ESCAPE '\\')",
                ],
                [
                    'connector' => QueryCriteria::CONNECTOR_AND,
                    'type' => QueryCriteria::CONDITION_TYPE_RAW,
                    'sql' => 'EXISTS (SELECT 1 FROM task_field_value search_field_1'
                        . ' WHERE search_field_1.task_id = task.id'
                        . ' AND search_field_1.field_id = :search_field_id_1'
                        . ' AND CAST(search_field_1.value AS REAL)'
                        . ' = CAST(:search_field_value_1 AS REAL))',
                ],
                [
                    'connector' => QueryCriteria::CONNECTOR_AND,
                    'type' => QueryCriteria::CONDITION_TYPE_RAW,
                    'sql' => 'EXISTS (SELECT 1 FROM task_field_value search_field_2'
                        . ' WHERE search_field_2.task_id = task.id'
                        . ' AND search_field_2.field_id = :search_field_id_2'
                        . ' AND search_field_2.value = :search_field_value_2)',
                ],
            ],
            $criteria->getWhereConditions(),
        );
    }

    public function testAddConditionsUsesSuppliedAliasPrefixAndTaskIdExpression(): void
    {
        $criteria = (new QueryCriteria())->select(TaskEntity::class);
        $parameters = [];

        TaskFieldFilterSql::addConditions(
            $criteria,
            $parameters,
            [['fieldId' => 9, 'fieldType' => 'date', 'value' => '2026-06-01']],
            'board_field',
            'project_task.task_id',
        );

        self::assertSame(
            ['board_field_id_0' => 9, 'board_field_value_0' => '2026-06-01'],
            $parameters,
        );
        self::assertSame(
            [[
                'connector' => QueryCriteria::CONNECTOR_AND,
                'type' => QueryCriteria::CONDITION_TYPE_RAW,
                'sql' => 'EXISTS (SELECT 1 FROM task_field_value board_field_0'
                    . ' WHERE board_field_0.task_id = project_task.task_id'
                    . ' AND board_field_0.field_id = :board_field_id_0'
                    . ' AND board_field_0.value = :board_field_value_0)',
            ]],
            $criteria->getWhereConditions(),
        );
    }

    public function testAddConditionsWithNoFiltersLeavesCriteriaAndParametersUnchanged(): void
    {
        $criteria = (new QueryCriteria())->select(TaskEntity::class);
        $parameters = ['existing' => 'keep'];

        TaskFieldFilterSql::addConditions(
            $criteria,
            $parameters,
            [],
            'search_field',
            'task.id',
        );

        self::assertSame(['existing' => 'keep'], $parameters);
        self::assertSame([], $criteria->getWhereConditions());
    }
}

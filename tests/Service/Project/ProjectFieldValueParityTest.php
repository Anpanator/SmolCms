<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Exception\BadRequestException;
use SmolCms\Exception\ProjectTaskValidationException;
use SmolCms\Service\DB\ProjectTaskFieldEntityService;
use SmolCms\Service\Project\ProjectFieldValueRules;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Project\ProjectTaskFieldFilterService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\UserFixtureTrait;

class ProjectFieldValueParityTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    #[Autowire]
    private ProjectService $projectService;

    #[Autowire]
    private TaskService $taskService;

    #[Autowire]
    private ProjectTaskFieldFilterService $filterService;

    #[Autowire]
    private ProjectTaskFieldEntityService $projectTaskFieldEntityService;

    public function testSavedValuesAndFiltersShareWhitespaceSelectAndCheckboxSemantics(): void
    {
        $owner = $this->createUserFixture('parity-values-owner', 'Parity User');
        $ownerId = $owner->getId();
        $detail = $this->projectService->createProject($ownerId, 'Parity values', 'parity-values', 'PV');
        $projectId = $detail['project']['id'];
        $fields = $this->projectService->createField(
            $ownerId,
            $projectId,
            'Summary',
            ProjectFieldType::TEXT,
            null,
            false,
        );
        $textFieldId = $fields[0]['id'];
        $fields = $this->projectService->createField(
            $ownerId,
            $projectId,
            'Severity',
            ProjectFieldType::SELECT,
            ['High', 'Low'],
            false,
        );
        $selectFieldId = $fields[1]['id'];
        $fields = $this->projectService->createField(
            $ownerId,
            $projectId,
            'Approved',
            ProjectFieldType::CHECKBOX,
            null,
            false,
        );
        $checkboxFieldId = $fields[2]['id'];

        $task = $this->taskService->createTask(
            $ownerId,
            'Parity task',
            '',
            5,
            [$projectId],
            fieldValues: [
                $textFieldId => 'padded',
                $selectFieldId => 'High',
                $checkboxFieldId => true,
            ],
        );
        $taskId = $task['id'];

        self::assertSame([], $this->filterService->normalize($projectId, [$textFieldId => '   ']));
        self::assertSame(
            [['fieldId' => $textFieldId, 'fieldType' => 'text', 'value' => 'padded']],
            $this->filterService->normalize($projectId, [$textFieldId => 'padded']),
        );
        $updated = $this->taskService->updateTask(
            $ownerId,
            $taskId,
            1,
            null,
            null,
            null,
            [$textFieldId => '  padded  '],
        );
        self::assertSame('  padded  ', $updated['fieldValues'][$textFieldId]);
        self::assertSame(
            [['fieldId' => $textFieldId, 'fieldType' => 'text', 'value' => '  padded  ']],
            $this->filterService->normalize($projectId, [$textFieldId => '  padded  ']),
        );

        $this->assertThrows(
            ProjectTaskValidationException::class,
            fn() => $this->taskService->updateTask(
                $ownerId,
                $taskId,
                2,
                null,
                null,
                null,
                [$selectFieldId => ' High '],
            ),
        );
        $this->assertThrows(
            BadRequestException::class,
            fn() => $this->filterService->normalize($projectId, [$selectFieldId => ' High ']),
        );
        self::assertSame(
            [['fieldId' => $selectFieldId, 'fieldType' => 'select', 'value' => 'High']],
            $this->filterService->normalize($projectId, [$selectFieldId => 'High']),
        );

        foreach ([[true, '1'], [false, '0'], [1, '1'], ['1', '1'], [0, '0'], ['0', '0']] as [$value, $expected]) {
            $saved = $this->taskService->createTask(
                $ownerId,
                'Checkbox ' . $expected,
                '',
                5,
                [$projectId],
                fieldValues: [$checkboxFieldId => $value],
            );
            self::assertSame($expected, $saved['fieldValues'][$checkboxFieldId]);
            self::assertSame(
                [['fieldId' => $checkboxFieldId, 'fieldType' => 'checkbox', 'value' => $expected]],
                $this->filterService->normalize($projectId, [$checkboxFieldId => $value]),
            );
        }
        foreach (['true', 'false', 2] as $invalidCheckbox) {
            $this->assertThrows(
                ProjectTaskValidationException::class,
                fn() => $this->taskService->createTask(
                    $ownerId,
                    'Invalid checkbox',
                    '',
                    5,
                    [$projectId],
                    fieldValues: [$checkboxFieldId => $invalidCheckbox],
                ),
            );
            $this->assertThrows(
                BadRequestException::class,
                fn() => $this->filterService->normalize($projectId, [$checkboxFieldId => $invalidCheckbox]),
            );
        }
    }

    public function testSavedValuesAndFiltersShareTextLengthLimits(): void
    {
        $owner = $this->createUserFixture('parity-length-owner', 'Parity User');
        $ownerId = $owner->getId();
        $detail = $this->projectService->createProject($ownerId, 'Parity length', 'parity-length', 'PL');
        $projectId = $detail['project']['id'];
        $fields = $this->projectService->createField(
            $ownerId,
            $projectId,
            'Summary',
            ProjectFieldType::TEXT,
            null,
            false,
        );
        $textFieldId = $fields[0]['id'];
        $maximum = str_repeat('x', ProjectFieldValueRules::TEXT_MAX_LENGTH);
        $overflow = str_repeat('x', ProjectFieldValueRules::TEXT_MAX_LENGTH + 1);

        $task = $this->taskService->createTask(
            $ownerId,
            'Maximum text',
            '',
            5,
            [$projectId],
            fieldValues: [$textFieldId => $maximum],
        );
        self::assertSame($maximum, $task['fieldValues'][$textFieldId]);
        self::assertSame(
            [['fieldId' => $textFieldId, 'fieldType' => 'text', 'value' => $maximum]],
            $this->filterService->normalize($projectId, [$textFieldId => $maximum]),
        );
        $this->assertThrows(
            ProjectTaskValidationException::class,
            fn() => $this->taskService->createTask(
                $ownerId,
                'Overflow text',
                '',
                5,
                [$projectId],
                fieldValues: [$textFieldId => $overflow],
            ),
        );
        $this->assertThrows(
            BadRequestException::class,
            fn() => $this->filterService->normalize($projectId, [$textFieldId => $overflow]),
        );
    }

    public function testLegacyAndNumericOptionsDecodeConsistentlyAcrossServicesAndFilters(): void
    {
        $owner = $this->createUserFixture('parity-options-owner', 'Parity User');
        $ownerId = $owner->getId();
        $detail = $this->projectService->createProject($ownerId, 'Parity options', 'parity-options', 'PO');
        $projectId = $detail['project']['id'];
        $fields = $this->projectService->createField(
            $ownerId,
            $projectId,
            'Severity',
            ProjectFieldType::SELECT,
            ['High', 'Low'],
            false,
        );
        $selectFieldId = $fields[0]['id'];

        $field = $this->projectTaskFieldEntityService->findOneForProject($projectId, $selectFieldId);
        self::assertNotNull($field);
        $field->setOptions('High, Low');
        $this->projectTaskFieldEntityService->update($field);

        $projectFields = $this->projectService->getProjectDetail($ownerId, $projectId)['project']['fields'];
        self::assertSame(['High', 'Low'], $projectFields[0]['options']);
        $task = $this->taskService->createTask(
            $ownerId,
            'Legacy options',
            '',
            5,
            [$projectId],
            fieldValues: [$selectFieldId => 'Low'],
        );
        $taskId = $task['id'];
        self::assertSame('Low', $task['fieldValues'][$selectFieldId]);
        self::assertSame(['High', 'Low'], $task['availableFields'][0]['options']);
        self::assertSame(
            [['fieldId' => $selectFieldId, 'fieldType' => 'select', 'value' => 'Low']],
            $this->filterService->normalize($projectId, [$selectFieldId => 'Low']),
        );

        $field = $this->projectTaskFieldEntityService->findOneForProject($projectId, $selectFieldId);
        self::assertNotNull($field);
        $field->setOptions('["One", 2, 3.5, true]');
        $this->projectTaskFieldEntityService->update($field);

        $projectFields = $this->projectService->getProjectDetail($ownerId, $projectId)['project']['fields'];
        self::assertSame(['One', '2', '3.5'], $projectFields[0]['options']);
        $updated = $this->taskService->updateTask(
            $ownerId,
            $taskId,
            1,
            null,
            null,
            null,
            [$selectFieldId => '2'],
        );
        self::assertSame('2', $updated['fieldValues'][$selectFieldId]);
        self::assertSame(['One', '2', '3.5'], $updated['availableFields'][0]['options']);
        self::assertSame(
            [['fieldId' => $selectFieldId, 'fieldType' => 'select', 'value' => '2']],
            $this->filterService->normalize($projectId, [$selectFieldId => '2']),
        );
    }

    public function testFieldAndStatePayloadsUseMatchingShapesAcrossProjectAndTaskResponses(): void
    {
        $owner = $this->createUserFixture('parity-payload-owner', 'Parity User');
        $ownerId = $owner->getId();
        $detail = $this->projectService->createProject($ownerId, 'Parity payload', 'parity-payload', 'PP');
        $projectId = $detail['project']['id'];
        $this->projectService->createField(
            $ownerId,
            $projectId,
            'Severity',
            ProjectFieldType::SELECT,
            ['High', 'Low'],
            true,
        );
        $task = $this->taskService->createTask($ownerId, 'Payload task', '', 5, [$projectId]);

        $projectDetail = $this->projectService->getProjectDetail($ownerId, $projectId);
        $taskDetail = $this->taskService->getTask($ownerId, $task['id']);
        self::assertSame($projectDetail['project']['states'], $taskDetail['projects'][0]['states']);
        $projectField = $projectDetail['project']['fields'][0];
        $availableField = $taskDetail['availableFields'][0];
        self::assertSame(
            ['id', 'projectId', 'name', 'fieldType', 'options', 'required', 'position'],
            array_keys($availableField),
        );
        self::assertSame($projectId, $availableField['projectId']);
        self::assertSame(
            $projectField,
            array_diff_key($availableField, ['projectId' => true]),
        );
    }
}

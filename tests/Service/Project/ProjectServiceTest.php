<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use DateTime;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Persistence\TaskFieldValueEntity;
use SmolCms\Exception\BadRequestException;
use SmolCms\Service\DB\ProjectTaskEntityService;
use SmolCms\Service\DB\TaskFieldValueEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\Exception\ProjectConflictException;
use SmolCms\Service\Project\Exception\ProjectForbiddenException;
use SmolCms\Service\Project\Exception\ProjectNotFoundException;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;

class ProjectServiceTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use ProjectTaskFixtureTrait;

    #[Autowire]
    private ProjectService $projectService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private ProjectTaskEntityService $projectTaskEntityService;

    #[Autowire]
    private TaskFieldValueEntityService $taskFieldValueEntityService;

    #[Autowire]
    private TaskCommentService $taskCommentService;

    #[Autowire]
    private TaskService $taskService;

    private int $projectShortSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectShortSequence = 0;
    }

    public function testCreateProjectCreatesDefaultStatesAndOwnerDetail(): void
    {
        $ownerId = $this->loginUserWithSuffix('create-owner');

        $detail = $this->projectService->createProject($ownerId, 'My Project', 'my-project', 'mp');

        self::assertTrue($detail['isOwner']);
        $project = $detail['project'];
        self::assertSame('My Project', $project['name']);
        self::assertSame('my-project', $project['slug']);
        self::assertSame('MP', $project['taskShort']);
        self::assertSame(['id' => $ownerId, 'displayName' => 'Project create-owner'], $project['owner']);
        self::assertSame([], $project['members']);
        self::assertSame([], $project['fields']);
        self::assertSame(
            ['Refinement', 'TODO', 'WIP', 'QA', 'Done', 'Rejected'],
            array_column($project['states'], 'name'),
        );
        self::assertSame(
            ['custom', 'todo', 'wip', 'custom', 'done', 'rejected'],
            array_column($project['states'], 'kind'),
        );
        self::assertSame([1, 2, 3, 4, 5, 6], array_column($project['states'], 'position'));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $project['created']);
    }

    public function testVisibilitySeparatesOwnedAndAssignedProjects(): void
    {
        $ownerId = $this->loginUserWithSuffix('visibility-owner');
        $memberId = $this->loginUserWithSuffix('visibility-member');
        $owned = $this->createProject($ownerId, 'visibility-owned');
        $shared = $this->createProject($ownerId, 'visibility-shared');
        $this->projectService->addMember($ownerId, self::projectId($shared), $memberId);

        $memberList = $this->projectService->listVisibleProjects($memberId);
        self::assertSame([], $memberList['owned']);
        self::assertCount(1, $memberList['assigned']);
        self::assertSame('visibility-shared', $memberList['assigned'][0]['slug']);
        self::assertFalse($memberList['assigned'][0]['isOwner']);

        $ownerList = $this->projectService->listVisibleProjects($ownerId);
        self::assertSame(
            ['visibility-owned', 'visibility-shared'],
            array_column($ownerList['owned'], 'slug'),
        );
        self::assertSame([], $ownerList['assigned']);
        self::assertTrue($ownerList['owned'][0]['isOwner']);

        self::assertSame(
            'visibility-shared',
            $this->projectService->getProjectDetail($memberId, self::projectId($shared))['project']['slug'],
        );
        self::assertNull($this->projectService->getProjectDetail($memberId, 999_999));
        $this->expectException(ProjectForbiddenException::class);
        $this->projectService->getProjectDetail($memberId, self::projectId($owned));
    }

    public function testCreateProjectRejectsDuplicateSlugAndInvalidInput(): void
    {
        $ownerId = $this->loginUserWithSuffix('duplicate-owner');
        $this->projectService->createProject($ownerId, 'Duplicate', 'duplicate-slug', 'DS');

        foreach (['duplicate-slug', 'DUPLICATE-SLUG'] as $slug) {
            try {
                $this->projectService->createProject($ownerId, 'Duplicate', $slug, 'DS');
                self::fail('Expected a slug conflict.');
            } catch (ProjectConflictException) {
                self::assertTrue(true);
            }
        }

        foreach ([
            ['', 'valid-slug', 'VS'],
            ['Name', 'Invalid Slug', 'VS'],
            ['Name', 'valid-slug', '1'],
            ['Name', 'valid-slug', 'TOO-LONG-SHORT'],
        ] as [$name, $slug, $taskShort]) {
            try {
                $this->projectService->createProject($ownerId, $name, $slug, $taskShort);
                self::fail('Expected invalid project input to be rejected.');
            } catch (BadRequestException) {
                self::assertTrue(true);
            }
        }
    }

    public function testCreateProjectRejectsDuplicateTaskShortCaseInsensitively(): void
    {
        $ownerId = $this->loginUserWithSuffix('duplicate-short-owner');
        $this->createProjectFixture($ownerId, 'dup');

        try {
            $this->projectService->createProject($ownerId, 'Duplicate short', 'duplicate-short', 'DUP');
            self::fail('Expected a task short conflict.');
        } catch (ProjectConflictException $exception) {
            self::assertSame('A project with this task short already exists.', $exception->getMessage());
        }

        self::assertCount(1, $this->projectService->listVisibleProjects($ownerId)['owned']);
    }

    public function testRenameKeepsSlugAndTaskShortImmutable(): void
    {
        $ownerId = $this->loginUserWithSuffix('rename-owner');
        $created = $this->createProject($ownerId, 'rename-project');

        $renamed = $this->projectService->renameProject(
            $ownerId,
            self::projectId($created),
            '  Renamed Project  ',
        );

        self::assertSame('Renamed Project', $renamed['project']['name']);
        self::assertSame($created['project']['slug'], $renamed['project']['slug']);
        self::assertSame($created['project']['taskShort'], $renamed['project']['taskShort']);
        self::assertNull($this->projectService->renameProject($ownerId, 999_999, 'Missing'));
    }

    public function testTransferOwnershipAddsOldOwnerAsMemberAndRemovesNewOwnerFromMembers(): void
    {
        $ownerId = $this->loginUserWithSuffix('transfer-owner');
        $newOwnerId = $this->loginUserWithSuffix('transfer-new-owner');
        $project = $this->createProject($ownerId, 'transfer-project');
        $projectId = self::projectId($project);
        $this->projectService->addMember($ownerId, $projectId, $newOwnerId);

        $transferred = $this->projectService->transferOwnership($ownerId, $projectId, $newOwnerId);

        self::assertSame($newOwnerId, $transferred['project']['owner']['id']);
        self::assertFalse($transferred['isOwner']);
        self::assertSame([$ownerId], array_column($transferred['project']['members'], 'id'));

        $newOwnerDetail = $this->projectService->getProjectDetail($newOwnerId, $projectId);
        self::assertTrue($newOwnerDetail['isOwner']);
        self::assertSame([$ownerId], array_column($newOwnerDetail['project']['members'], 'id'));

        $this->expectException(ProjectForbiddenException::class);
        $this->projectService->transferOwnership($ownerId, $projectId, $ownerId);
    }

    public function testMemberManagementRejectsMissingUsersOwnerAndDuplicates(): void
    {
        $ownerId = $this->loginUserWithSuffix('member-owner');
        $memberId = $this->loginUserWithSuffix('member-member');
        $projectId = self::projectId($this->createProject($ownerId, 'member-project'));

        $detail = $this->projectService->addMember($ownerId, $projectId, $memberId);
        self::assertSame([$memberId], array_column($detail['project']['members'], 'id'));

        try {
            $this->projectService->addMember($ownerId, $projectId, $memberId);
            self::fail('Expected an already-assigned conflict.');
        } catch (ProjectConflictException) {
            self::assertTrue(true);
        }
        try {
            $this->projectService->addMember($ownerId, $projectId, $ownerId);
            self::fail('Expected an owner conflict.');
        } catch (ProjectConflictException) {
            self::assertTrue(true);
        }
        $this->expectException(ProjectNotFoundException::class);
        $this->projectService->addMember($ownerId, $projectId, 999_999);
    }

    public function testRemoveMemberReturnsFalseForNonMembersAndAllowsReassignment(): void
    {
        $ownerId = $this->loginUserWithSuffix('remove-owner');
        $memberId = $this->loginUserWithSuffix('remove-member');
        $projectId = self::projectId($this->createProject($ownerId, 'remove-project'));

        self::assertFalse($this->projectService->removeMember($ownerId, $projectId, $memberId));
        self::assertFalse($this->projectService->removeMember($ownerId, $projectId, $ownerId));

        $this->projectService->addMember($ownerId, $projectId, $memberId);
        self::assertTrue($this->projectService->removeMember($ownerId, $projectId, $memberId));
        self::assertFalse($this->projectService->removeMember($ownerId, $projectId, $memberId));

        $this->projectService->addMember($ownerId, $projectId, $memberId);
        self::assertSame(
            [$memberId],
            array_column(
                $this->projectService->getProjectDetail($ownerId, $projectId)['project']['members'],
                'id',
            ),
        );
    }

    public function testStatesCanBeAddedRemovedWithReplacementAndMandatoryStatesAreProtected(): void
    {
        $ownerId = $this->loginUserWithSuffix('state-owner');
        $projectId = self::projectId($this->createProject($ownerId, 'state-project', 'SP'));
        $states = $this->stateIds($this->projectService->getStates($ownerId, $projectId));

        $created = $this->projectService->createState($ownerId, $projectId, '  Review  ');
        self::assertSame('Review', $created[6]['name']);
        self::assertSame('custom', $created[6]['kind']);
        self::assertSame(7, $created[6]['position']);
        $reviewId = $created[6]['id'];

        try {
            $this->projectService->createState($ownerId, $projectId, 'review');
            self::fail('Expected a duplicate state name conflict.');
        } catch (ProjectConflictException) {
            self::assertTrue(true);
        }
        try {
            $this->projectService->createState($ownerId, $projectId, 'Second WIP', ProjectStateKind::WIP);
            self::fail('Expected a duplicate mandatory kind conflict.');
        } catch (ProjectConflictException) {
            self::assertTrue(true);
        }
        try {
            $this->projectService->createState(
                $ownerId,
                $projectId,
                'Second rejected',
                ProjectStateKind::REJECTED,
            );
            self::fail('Expected a duplicate Rejected kind conflict.');
        } catch (ProjectConflictException) {
            self::assertTrue(true);
        }
        foreach (['TODO', 'Rejected'] as $mandatoryState) {
            try {
                $this->projectService->removeState(
                    $ownerId,
                    $projectId,
                    $states[$mandatoryState],
                    $states['WIP'],
                );
                self::fail('Expected mandatory state removal to be rejected.');
            } catch (ProjectConflictException) {
                self::assertTrue(true);
            }
        }

        $task = $this->createTaskFixture('Reassign me', 5);
        $this->addTaskToProjectFixture($projectId, $task->getId(), $reviewId, 'SP-1');
        $remainingStates = $this->projectService->removeState(
            $ownerId,
            $projectId,
            $reviewId,
            $states['QA'],
        );

        self::assertNotContains($reviewId, array_column($remainingStates, 'id'));
        self::assertSame(
            $states['QA'],
            $this->projectTaskEntityService->findOne($projectId, IdTestUtils::requireId($task->getId()))?->getStateId(),
        );

        try {
            $this->projectService->removeState($ownerId, $projectId, $states['QA'], $states['QA']);
            self::fail('Expected the replacement to differ from the removed state.');
        } catch (BadRequestException) {
            self::assertTrue(true);
        }
        try {
            $this->projectService->removeState($ownerId, $projectId, 999_999, $states['QA']);
            self::fail('Expected an unknown state to be rejected.');
        } catch (ProjectNotFoundException) {
            self::assertTrue(true);
        }
        $temporaryStates = $this->stateIds(
            $this->projectService->createState($ownerId, $projectId, 'Temporary'),
        );
        try {
            $this->projectService->removeState($ownerId, $projectId, $temporaryStates['Temporary'], 999_999);
            self::fail('Expected an unknown replacement state to be rejected.');
        } catch (BadRequestException $exception) {
            self::assertSame('The replacement state does not exist in this project.', $exception->getMessage());
        }
    }

    public function testFieldsSupportSelectOptionsAndCrud(): void
    {
        $ownerId = $this->loginUserWithSuffix('field-owner');
        $projectId = self::projectId($this->createProject($ownerId, 'field-project'));

        $fields = $this->projectService->createField(
            $ownerId,
            $projectId,
            '  Severity  ',
            ProjectFieldType::SELECT,
            [' High ', 'Low', 'High'],
            true,
        );
        self::assertCount(1, $fields);
        self::assertSame('Severity', $fields[0]['name']);
        self::assertSame('select', $fields[0]['fieldType']);
        self::assertSame(['High', 'Low'], $fields[0]['options']);
        self::assertTrue($fields[0]['required']);
        self::assertSame(1, $fields[0]['position']);
        $fieldId = $fields[0]['id'];

        try {
            $this->projectService->createField(
                $ownerId,
                $projectId,
                'severity',
                ProjectFieldType::TEXT,
                null,
                false,
            );
            self::fail('Expected a duplicate field name conflict.');
        } catch (ProjectConflictException) {
            self::assertTrue(true);
        }
        try {
            $this->projectService->createField(
                $ownerId,
                $projectId,
                'Empty select',
                ProjectFieldType::SELECT,
                [],
                false,
            );
            self::fail('Expected select options to be required.');
        } catch (BadRequestException) {
            self::assertTrue(true);
        }

        $textFields = $this->projectService->createField(
            $ownerId,
            $projectId,
            'Notes',
            ProjectFieldType::TEXT,
            ['ignored'],
            false,
        );
        self::assertSame([], $textFields[1]['options']);
        $notesId = $textFields[1]['id'];

        $updated = $this->projectService->updateField(
            $ownerId,
            $projectId,
            $notesId,
            'Priority note',
            ProjectFieldType::NUMBER,
            null,
            true,
        );
        self::assertSame('Priority note', $updated[1]['name']);
        self::assertSame('number', $updated[1]['fieldType']);
        self::assertSame([], $updated[1]['options']);
        self::assertTrue($updated[1]['required']);

        $updated = $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            ProjectFieldType::CHECKBOX,
            null,
            null,
        );
        self::assertSame('checkbox', $updated[0]['fieldType']);
        self::assertSame([], $updated[0]['options']);
        self::assertTrue($updated[0]['required']);

        $task = $this->createTaskFixture('Field value holder', 2);
        $taskId = IdTestUtils::requireId($task->getId());
        $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
            id: null,
            taskId: $taskId,
            fieldId: $fieldId,
            value: 'High',
        ));
        self::assertNotNull($this->taskFieldValueEntityService->findOne($taskId, $fieldId));

        $remainingFields = $this->projectService->removeField($ownerId, $projectId, $fieldId);
        self::assertSame([$notesId], array_column($remainingFields, 'id'));
        self::assertNull($this->taskFieldValueEntityService->findOne($taskId, $fieldId));

        $this->expectException(ProjectNotFoundException::class);
        $this->projectService->removeField($ownerId, $projectId, $fieldId);
    }

    public function testFieldDefinitionChangesRequireAllStoredValuesToRemainValid(): void
    {
        $ownerId = $this->loginUserWithSuffix('field-change-owner');
        $created = $this->createProject($ownerId, 'field-change-project', 'FC');
        $projectId = self::projectId($created);
        $states = self::stateIds($created['project']['states']);

        $firstTask = $this->createTaskFixture('First value holder', 5);
        $firstTaskId = IdTestUtils::requireId($firstTask->getId());
        $this->addTaskToProjectFixture($projectId, $firstTaskId, $states['TODO'], 'FC-1');
        $secondTask = $this->createTaskFixture('Second value holder', 5);
        $secondTaskId = IdTestUtils::requireId($secondTask->getId());
        $this->addTaskToProjectFixture($projectId, $secondTaskId, $states['TODO'], 'FC-2');

        $fields = $this->projectService->createField(
            $ownerId,
            $projectId,
            'Value',
            ProjectFieldType::TEXT,
            null,
            false,
        );
        $fieldId = $fields[0]['id'];
        $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
            id: null,
            taskId: $firstTaskId,
            fieldId: $fieldId,
            value: 'not-a-number',
        ));
        $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
            id: null,
            taskId: $secondTaskId,
            fieldId: $fieldId,
            value: '42',
        ));

        $this->assertThrows(ProjectConflictException::class, fn() => $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            'Renamed',
            ProjectFieldType::NUMBER,
        ));
        $unchanged = $this->projectService->getProjectDetail($ownerId, $projectId)['project']['fields'][0];
        self::assertSame('Value', $unchanged['name']);
        self::assertSame('text', $unchanged['fieldType']);
        self::assertSame(
            'not-a-number',
            $this->taskFieldValueEntityService->findOne($firstTaskId, $fieldId)?->getValue(),
        );

        $this->setStoredFieldValue($firstTaskId, $fieldId, '12.5');
        $numberFields = $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            ProjectFieldType::NUMBER,
        );
        self::assertSame('number', $numberFields[0]['fieldType']);
        self::assertSame(
            '12.5',
            $this->taskFieldValueEntityService->findOne($firstTaskId, $fieldId)?->getValue(),
        );
        self::assertSame(
            '42',
            $this->taskFieldValueEntityService->findOne($secondTaskId, $fieldId)?->getValue(),
        );
        $this->taskFieldValueEntityService->deleteOne($secondTaskId, $fieldId);

        $this->assertThrows(ProjectConflictException::class, fn() => $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            ProjectFieldType::DATE,
        ));
        $this->setStoredFieldValue($firstTaskId, $fieldId, '2026-02-30');
        $this->assertThrows(ProjectConflictException::class, fn() => $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            ProjectFieldType::DATE,
        ));
        $this->setStoredFieldValue($firstTaskId, $fieldId, '2026-12-06');
        $dateFields = $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            ProjectFieldType::DATE,
        );
        self::assertSame('date', $dateFields[0]['fieldType']);

        $this->assertThrows(ProjectConflictException::class, fn() => $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            ProjectFieldType::CHECKBOX,
        ));
        $this->setStoredFieldValue($firstTaskId, $fieldId, 'true');
        $this->assertThrows(ProjectConflictException::class, fn() => $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            ProjectFieldType::CHECKBOX,
        ));
        $this->setStoredFieldValue($firstTaskId, $fieldId, '1');
        $checkboxFields = $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            ProjectFieldType::CHECKBOX,
        );
        self::assertSame('checkbox', $checkboxFields[0]['fieldType']);

        $this->assertThrows(ProjectConflictException::class, fn() => $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            ProjectFieldType::SELECT,
            ['Yes', 'No'],
        ));
        $this->setStoredFieldValue($firstTaskId, $fieldId, 'Yes');
        $selectFields = $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            ProjectFieldType::SELECT,
            ['Yes', 'No'],
        );
        self::assertSame('select', $selectFields[0]['fieldType']);
        self::assertSame(['Yes', 'No'], $selectFields[0]['options']);

        $this->assertThrows(ProjectConflictException::class, fn() => $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            null,
            ['No'],
        ));
        $updatedSelect = $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            null,
            ['Yes', 'Maybe'],
        );
        self::assertSame(['Yes', 'Maybe'], $updatedSelect[0]['options']);

        $this->setStoredFieldValue($firstTaskId, $fieldId, 'Maybe');
        $this->assertThrows(ProjectConflictException::class, fn() => $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            null,
            ['Yes'],
        ));
        self::assertSame(
            'Maybe',
            $this->taskFieldValueEntityService->findOne($firstTaskId, $fieldId)?->getValue(),
        );
        self::assertSame(
            ['Yes', 'Maybe'],
            $this->projectService->getProjectDetail($ownerId, $projectId)['project']['fields'][0]['options'],
        );

        $this->setStoredFieldValue($firstTaskId, $fieldId, 'Yes');
        $this->projectService->updateField($ownerId, $projectId, $fieldId, null, null, ['Yes']);
        $textFields = $this->projectService->updateField(
            $ownerId,
            $projectId,
            $fieldId,
            null,
            ProjectFieldType::TEXT,
        );
        self::assertSame('text', $textFields[0]['fieldType']);
        self::assertSame([], $textFields[0]['options']);
        self::assertSame(
            'Yes',
            $this->taskFieldValueEntityService->findOne($firstTaskId, $fieldId)?->getValue(),
        );
    }

    public function testBoardOrdersColumnsAndPaginatesDoneTasks(): void
    {
        $ownerId = $this->loginUserWithSuffix('board-owner');
        $projectId = self::projectId($this->createProject($ownerId, 'board-project', 'BP'));
        $states = $this->stateIds($this->projectService->getStates($ownerId, $projectId));

        $sequence = 1;
        foreach ([3, 9, 5, 1, 10] as $priority) {
            $task = $this->createTaskFixture('Todo priority ' . $priority, $priority);
            $this->addTaskToProjectFixture($projectId, $task->getId(), $states['TODO'], 'BP-' . $sequence++);
        }

        $base = new DateTime('2026-01-01 10:00:00');
        $doneTaskIds = [];
        for ($index = 0; $index < 12; $index++) {
            $task = $this->createTaskFixture('Done task ' . $index, 5);
            $doneTaskIds[$index] = $task->getId();
            $this->addTaskToProjectFixture(
                $projectId,
                $task->getId(),
                $states['Done'],
                'BP-' . $sequence++,
                $base->modify('+' . $index . ' seconds'),
            );
        }

        $rejectedBase = new DateTime('2026-01-02 10:00:00');
        $rejectedTaskIds = [];
        for ($index = 0; $index < 12; $index++) {
            $task = $this->createTaskFixture('Rejected task ' . $index, 5);
            $rejectedTaskIds[$index] = $task->getId();
            $this->addTaskToProjectFixture(
                $projectId,
                $task->getId(),
                $states['Rejected'],
                'BP-' . $sequence++,
                $rejectedBase->modify('+' . $index . ' seconds'),
            );
        }

        $board = $this->projectService->getBoard($ownerId, $projectId, 10, 0);

        self::assertSame($projectId, $board['project']['id']);
        self::assertCount(6, $board['columns']);
        self::assertSame(
            ['Refinement', 'TODO', 'WIP', 'QA', 'Done', 'Rejected'],
            array_column($board['columns'], 'state')
                |> array_column(?, 'name'),
        );

        $todoColumn = $board['columns'][1];
        self::assertSame(5, $todoColumn['total']);
        self::assertFalse($todoColumn['hasMore']);
        self::assertSame([1, 3, 5, 9, 10], array_column($todoColumn['tasks'], 'priority'));

        $doneColumn = $board['columns'][4];
        self::assertSame(12, $doneColumn['total']);
        self::assertTrue($doneColumn['hasMore']);
        self::assertCount(10, $doneColumn['tasks']);
        self::assertSame(IdTestUtils::requireId($doneTaskIds[11]), $doneColumn['tasks'][0]['id']);
        self::assertSame($states['Done'], $doneColumn['tasks'][0]['stateId']);
        self::assertSame('BP-17', $doneColumn['tasks'][0]['projectIdValue']);

        $rejectedColumn = $board['columns'][5];
        self::assertSame(12, $rejectedColumn['total']);
        self::assertTrue($rejectedColumn['hasMore']);
        self::assertCount(10, $rejectedColumn['tasks']);
        self::assertSame(IdTestUtils::requireId($rejectedTaskIds[11]), $rejectedColumn['tasks'][0]['id']);
        self::assertSame($states['Rejected'], $rejectedColumn['tasks'][0]['stateId']);
        self::assertSame('BP-29', $rejectedColumn['tasks'][0]['projectIdValue']);

        $secondPage = $this->projectService->getBoard($ownerId, $projectId, 10, 10);
        self::assertCount(2, $secondPage['columns'][4]['tasks']);
        self::assertFalse($secondPage['columns'][4]['hasMore']);
        self::assertSame(IdTestUtils::requireId($doneTaskIds[1]), $secondPage['columns'][4]['tasks'][0]['id']);
        self::assertCount(2, $secondPage['columns'][5]['tasks']);
        self::assertFalse($secondPage['columns'][5]['hasMore']);
        self::assertSame(IdTestUtils::requireId($rejectedTaskIds[1]), $secondPage['columns'][5]['tasks'][0]['id']);

        $forbiddenUserId = $this->loginUserWithSuffix('board-outsider');
        try {
            $this->projectService->getBoard($forbiddenUserId, $projectId);
            self::fail('Expected an invisible board to be forbidden.');
        } catch (ProjectForbiddenException) {
            self::assertTrue(true);
        }
        self::assertNull($this->projectService->getBoard($ownerId, 999_999));

        foreach ([[0, 0], [51, 0], [10, -1]] as [$limit, $offset]) {
            try {
                $this->projectService->getBoard($ownerId, $projectId, $limit, $offset);
                self::fail('Expected invalid board pagination to be rejected.');
            } catch (BadRequestException) {
                self::assertTrue(true);
            }
        }
    }

    public function testBoardReportsDependenciesHiddenFromTheViewer(): void
    {
        $ownerId = $this->loginUserWithSuffix('board-hidden-owner');
        $memberId = $this->loginUserWithSuffix('board-hidden-member');
        $visibleProjectId = self::projectId($this->createProject($ownerId, 'board-hidden-visible'));
        $hiddenProjectId = self::projectId($this->createProject($ownerId, 'board-hidden-hidden'));
        $this->projectService->addMember($ownerId, $visibleProjectId, $memberId);
        $visibleStates = $this->stateIds($this->projectService->getStates($ownerId, $visibleProjectId));

        $task = IdTestUtils::requireId($this->taskService->createTask(
            $ownerId,
            'Member task',
            '',
            5,
            [$visibleProjectId],
        )['id']);
        $hiddenBlocker = $this->taskService->createTask(
            $ownerId,
            'Hidden blocker title',
            '',
            5,
            [$hiddenProjectId],
        );
        $visibleBlocker = $this->taskService->createTask(
            $ownerId,
            'Visible blocker',
            '',
            5,
            [$visibleProjectId],
        );
        $plainTask = IdTestUtils::requireId($this->taskService->createTask(
            $ownerId,
            'Plain member task',
            '',
            5,
            [$visibleProjectId],
        )['id']);
        $this->taskService->addDependency($ownerId, $task, $hiddenBlocker['id']);
        $this->taskService->addDependency($ownerId, $task, $visibleBlocker['id']);
        $this->taskService->updateState(
            $ownerId,
            $visibleProjectId,
            $visibleBlocker['id'],
            $visibleStates['Done'],
        );

        $memberBoard = $this->projectService->getBoard($memberId, $visibleProjectId);
        $memberTasks = array_column($memberBoard['columns'][1]['tasks'], null, 'id');
        self::assertSame(1, $memberTasks[$task]['hiddenDependencyCount']);
        self::assertSame(0, $memberTasks[$plainTask]['hiddenDependencyCount']);
        self::assertStringNotContainsString(
            'Hidden blocker title',
            json_encode($memberBoard, JSON_THROW_ON_ERROR),
        );

        $ownerBoard = $this->projectService->getBoard($ownerId, $visibleProjectId);
        $ownerTasks = array_column($ownerBoard['columns'][1]['tasks'], null, 'id');
        self::assertSame(0, $ownerTasks[$task]['hiddenDependencyCount']);
        self::assertSame(0, $ownerTasks[$plainTask]['hiddenDependencyCount']);
    }

    public function testBoardMarksTasksWithUnresolvedDecisionComments(): void
    {
        $ownerId = $this->loginUserWithSuffix('board-decision-owner');
        $projectId = self::projectId($this->createProject($ownerId, 'board-decision-project', 'BD'));
        $states = $this->stateIds($this->projectService->getStates($ownerId, $projectId));

        $unresolvedTodoId = IdTestUtils::requireId($this->createTaskFixture('Unresolved todo', 3)->getId());
        $ordinaryTodoId = IdTestUtils::requireId($this->createTaskFixture('Ordinary todo', 4)->getId());
        $resolvedTodoId = IdTestUtils::requireId($this->createTaskFixture('Resolved todo', 5)->getId());
        $plainTodoId = IdTestUtils::requireId($this->createTaskFixture('Plain todo', 6)->getId());
        foreach ([
            [$unresolvedTodoId, 'BD-1'],
            [$ordinaryTodoId, 'BD-2'],
            [$resolvedTodoId, 'BD-3'],
            [$plainTodoId, 'BD-4'],
        ] as [$taskId, $projectIdValue]) {
            $this->addTaskToProjectFixture($projectId, $taskId, $states['TODO'], $projectIdValue);
        }

        self::assertNotNull($this->taskCommentService->createComment(
            $ownerId,
            $unresolvedTodoId,
            'Needs a decision',
            ['type' => 'simple'],
        ));
        self::assertNotNull($this->taskCommentService->createComment($ownerId, $ordinaryTodoId, 'Just a note'));
        $resolvedComment = $this->taskCommentService->createComment(
            $ownerId,
            $resolvedTodoId,
            'Already decided',
            ['type' => 'simple'],
        );
        self::assertNotNull($resolvedComment);
        self::assertNotNull($this->taskCommentService->resolveDecision(
            $ownerId,
            $resolvedTodoId,
            $resolvedComment['id'],
            $resolvedComment['decision']['options'][0]['id'],
            null,
        ));

        $doneTaskIds = [];
        $doneBase = new DateTime('2026-03-01 10:00:00');
        for ($index = 0; $index < 11; $index++) {
            $task = $this->createTaskFixture('Decision done ' . $index, 4);
            $doneTaskIds[$index] = IdTestUtils::requireId($task->getId());
            $this->addTaskToProjectFixture(
                $projectId,
                $doneTaskIds[$index],
                $states['Done'],
                'BD-' . (5 + $index),
                $doneBase->modify('+' . $index . ' seconds'),
            );
        }
        self::assertNotNull($this->taskCommentService->createComment(
            $ownerId,
            $doneTaskIds[10],
            'First page decision',
            ['type' => 'simple'],
        ));
        self::assertNotNull($this->taskCommentService->createComment(
            $ownerId,
            $doneTaskIds[0],
            'Second page decision',
            ['type' => 'simple'],
        ));

        $rejectedTaskId = IdTestUtils::requireId($this->createTaskFixture('Decision rejected', 4)->getId());
        $this->addTaskToProjectFixture($projectId, $rejectedTaskId, $states['Rejected'], 'BD-16');
        self::assertNotNull($this->taskCommentService->createComment(
            $ownerId,
            $rejectedTaskId,
            'Rejected decision',
            ['type' => 'simple'],
        ));

        $board = $this->projectService->getBoard($ownerId, $projectId);
        $flags = $this->boardDecisionFlags($board);
        self::assertTrue($flags[$unresolvedTodoId]);
        self::assertFalse($flags[$ordinaryTodoId]);
        self::assertFalse($flags[$resolvedTodoId]);
        self::assertFalse($flags[$plainTodoId]);
        self::assertTrue($flags[$doneTaskIds[10]]);
        self::assertFalse($flags[$doneTaskIds[5]]);
        self::assertTrue($flags[$rejectedTaskId]);

        $secondPage = $this->projectService->getBoard($ownerId, $projectId, 10, 10);
        $secondPageFlags = $this->boardDecisionFlags($secondPage);
        self::assertTrue($secondPageFlags[$doneTaskIds[0]]);
    }

    public function testBoardBreaksEqualPriorityTiesByTaskId(): void
    {
        $ownerId = $this->loginUserWithSuffix('board-tie-owner');
        $projectId = self::projectId($this->createProject($ownerId, 'board-tie-project', 'TIE'));
        $states = $this->stateIds($this->projectService->getStates($ownerId, $projectId));

        $taskIds = [];
        foreach (['First tie', 'Second tie', 'Third tie'] as $index => $title) {
            $task = $this->createTaskFixture($title, 5);
            $taskIds[] = IdTestUtils::requireId($task->getId());
            $this->addTaskToProjectFixture(
                $projectId,
                $task->getId(),
                $states['TODO'],
                'TIE-' . ($index + 1),
            );
        }

        $board = $this->projectService->getBoard($ownerId, $projectId);

        self::assertSame([5, 5, 5], array_column($board['columns'][1]['tasks'], 'priority'));
        self::assertSame($taskIds, array_column($board['columns'][1]['tasks'], 'id'));
    }

    public function testBoardFiltersBySearchTextAndCustomFieldValues(): void
    {
        $ownerId = $this->loginUserWithSuffix('board-filter-owner');
        $projectId = self::projectId($this->createProject($ownerId, 'board-filter-project', 'BF'));
        $states = $this->stateIds($this->projectService->getStates($ownerId, $projectId));

        $this->projectService->createField(
            $ownerId,
            $projectId,
            'Summary',
            ProjectFieldType::TEXT,
            null,
            false,
        );
        $this->projectService->createField(
            $ownerId,
            $projectId,
            'Estimate',
            ProjectFieldType::NUMBER,
            null,
            false,
        );
        $this->projectService->createField(
            $ownerId,
            $projectId,
            'Due',
            ProjectFieldType::DATE,
            null,
            false,
        );
        $this->projectService->createField(
            $ownerId,
            $projectId,
            'Severity',
            ProjectFieldType::SELECT,
            ['High', 'Low'],
            false,
        );
        $fields = $this->projectService->createField(
            $ownerId,
            $projectId,
            'Approved',
            ProjectFieldType::CHECKBOX,
            null,
            false,
        );
        $fieldIds = array_column($fields, 'id', 'name');

        $firstTaskId = IdTestUtils::requireId($this->createTaskFixture('Fix login bug', 3)->getId());
        $secondTaskId = IdTestUtils::requireId($this->createTaskFixture('Write docs', 4)->getId());
        $thirdTaskId = IdTestUtils::requireId($this->createTaskFixture('Unrelated chore', 5)->getId());
        $this->addTaskToProjectFixture($projectId, $firstTaskId, $states['TODO'], 'BF-1');
        $this->addTaskToProjectFixture($projectId, $secondTaskId, $states['TODO'], 'BF-2');
        $this->addTaskToProjectFixture($projectId, $thirdTaskId, $states['TODO'], 'BF-3');

        foreach (['Summary' => 'Login fails', 'Estimate' => '5', 'Due' => '2026-05-01', 'Severity' => 'High', 'Approved' => '1'] as $name => $value) {
            $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
                id: null,
                taskId: $firstTaskId,
                fieldId: $fieldIds[$name],
                value: $value,
            ));
        }
        foreach (['Summary' => 'Docs draft', 'Estimate' => '10', 'Due' => '2026-06-01', 'Severity' => 'Low', 'Approved' => '0'] as $name => $value) {
            $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
                id: null,
                taskId: $secondTaskId,
                fieldId: $fieldIds[$name],
                value: $value,
            ));
        }

        $board = $this->projectService->getBoard($ownerId, $projectId);
        self::assertSame(
            array_keys($fieldIds),
            array_column($board['project']['fields'], 'name'),
        );

        $assertTodoMatches = function (array $board, array $expectedTaskIds): void {
            $column = $board['columns'][1];
            self::assertSame(count($expectedTaskIds), $column['total']);
            self::assertFalse($column['hasMore']);
            self::assertSame(
                $expectedTaskIds,
                array_column($column['tasks'], 'id'),
            );
        };

        $assertTodoMatches(
            $this->projectService->getBoard($ownerId, $projectId, 10, 0, 'LOGIN'),
            [$firstTaskId],
        );
        $assertTodoMatches(
            $this->projectService->getBoard($ownerId, $projectId, 10, 0, 'bf-2'),
            [$secondTaskId],
        );
        $assertTodoMatches(
            $this->projectService->getBoard($ownerId, $projectId, 10, 0, null, [
                $fieldIds['Summary'] => 'DOCS',
            ]),
            [$secondTaskId],
        );
        $assertTodoMatches(
            $this->projectService->getBoard($ownerId, $projectId, 10, 0, null, [
                $fieldIds['Estimate'] => '5.0',
            ]),
            [$firstTaskId],
        );
        $assertTodoMatches(
            $this->projectService->getBoard($ownerId, $projectId, 10, 0, null, [
                $fieldIds['Due'] => '2026-06-01',
            ]),
            [$secondTaskId],
        );
        $assertTodoMatches(
            $this->projectService->getBoard($ownerId, $projectId, 10, 0, null, [
                $fieldIds['Severity'] => 'High',
            ]),
            [$firstTaskId],
        );
        $assertTodoMatches(
            $this->projectService->getBoard($ownerId, $projectId, 10, 0, null, [
                $fieldIds['Approved'] => '0',
            ]),
            [$secondTaskId],
        );
        $assertTodoMatches(
            $this->projectService->getBoard($ownerId, $projectId, 10, 0, 'login', [
                $fieldIds['Severity'] => 'High',
                $fieldIds['Approved'] => true,
            ]),
            [$firstTaskId],
        );
        $assertTodoMatches(
            $this->projectService->getBoard($ownerId, $projectId, 10, 0, 'missing'),
            [],
        );
        $assertTodoMatches(
            $this->projectService->getBoard($ownerId, $projectId, 10, 0, null, [
                $fieldIds['Summary'] => '   ',
            ]),
            [$firstTaskId, $secondTaskId, $thirdTaskId],
        );

        $invalidFilters = [
            [999_999 => 'anything'],
            [$fieldIds['Summary'] => ['nested']],
            [$fieldIds['Estimate'] => 'abc'],
            [$fieldIds['Due'] => '2026-02-30'],
            [$fieldIds['Severity'] => 'Medium'],
            [$fieldIds['Approved'] => 'yes'],
        ];
        foreach ($invalidFilters as $fieldValues) {
            try {
                $this->projectService->getBoard($ownerId, $projectId, 10, 0, null, $fieldValues);
                self::fail('Expected an invalid field filter to be rejected.');
            } catch (BadRequestException) {
                self::assertTrue(true);
            }
        }
        try {
            $this->projectService->getBoard(
                $ownerId,
                $projectId,
                10,
                0,
                str_repeat('x', ProjectService::BOARD_QUERY_MAX_LENGTH + 1),
            );
            self::fail('Expected an overlong board search to be rejected.');
        } catch (BadRequestException) {
            self::assertTrue(true);
        }
    }

    public function testBoardSearchMatchesUnicodeCaseInsensitivelyForTitlesAndTextFields(): void
    {
        $ownerId = $this->loginUserWithSuffix('board-unicode-owner');
        $projectId = self::projectId($this->createProject($ownerId, 'board-unicode-project'));
        $fields = $this->projectService->createField(
            $ownerId,
            $projectId,
            'Summary',
            ProjectFieldType::TEXT,
            null,
            false,
        );
        $summaryFieldId = $fields[0]['id'];

        $umlautTask = $this->taskService->createTask(
            $ownerId,
            'Ärger auf dem Board',
            '',
            5,
            [$projectId],
            fieldValues: [$summaryFieldId => 'Éclair Überraschung'],
        );
        $esszettTask = $this->taskService->createTask(
            $ownerId,
            'Straße zum Ziel',
            '',
            5,
            [$projectId],
            fieldValues: [$summaryFieldId => 'GROSSE Straße'],
        );
        $literalTask = $this->taskService->createTask(
            $ownerId,
            '100%_sicher richtig',
            '',
            5,
            [$projectId],
            fieldValues: [$summaryFieldId => '100%_notiert'],
        );
        $this->taskService->createTask(
            $ownerId,
            '1000X sicher falsch',
            '',
            5,
            [$projectId],
            fieldValues: [$summaryFieldId => '100Xnotiert'],
        );

        $todoTaskIds = function (array $board): array {
            return array_column($board['columns'][1]['tasks'], 'id');
        };
        $todoTotal = function (array $board): int {
            return $board['columns'][1]['total'];
        };

        foreach (['ärger', 'ÄRGER', 'auf dem'] as $query) {
            $board = $this->projectService->getBoard($ownerId, $projectId, 10, 0, $query);
            self::assertSame([$umlautTask['id']], $todoTaskIds($board), $query);
            self::assertSame(1, $todoTotal($board), $query);
        }
        self::assertSame(
            [$esszettTask['id']],
            $todoTaskIds($this->projectService->getBoard($ownerId, $projectId, 10, 0, 'STRASSE')),
        );
        self::assertSame(
            [$literalTask['id']],
            $todoTaskIds($this->projectService->getBoard($ownerId, $projectId, 10, 0, '100%_')),
        );

        foreach (['éclair', 'ÉCLAIR', 'überraschung', 'ÜBERRASCHUNG'] as $filter) {
            $board = $this->projectService->getBoard($ownerId, $projectId, 10, 0, null, [
                $summaryFieldId => $filter,
            ]);
            self::assertSame([$umlautTask['id']], $todoTaskIds($board), $filter);
            self::assertSame(1, $todoTotal($board), $filter);
        }
        self::assertSame(
            [$esszettTask['id']],
            $todoTaskIds($this->projectService->getBoard($ownerId, $projectId, 10, 0, null, [
                $summaryFieldId => 'grosse strasse',
            ])),
        );
        self::assertSame(
            [$literalTask['id']],
            $todoTaskIds($this->projectService->getBoard($ownerId, $projectId, 10, 0, null, [
                $summaryFieldId => '100%_',
            ])),
        );
    }

    /** @return array<int, bool> */
    private function boardDecisionFlags(array $board): array
    {
        $flags = [];
        foreach ($board['columns'] as $column) {
            foreach ($column['tasks'] as $task) {
                $flags[(int)$task['id']] = $task['hasUnresolvedDecision'];
            }
        }

        return $flags;
    }

    private function loginUserWithSuffix(string $suffix): int
    {
        $loginName = 'project-service-' . $suffix;
        $this->loginUser($loginName, 'Project ' . $suffix);

        return IdTestUtils::requireId($this->userService->findOneByLoginName($loginName)?->getId());
    }

    /** @return array{project: array<string, mixed>, isOwner: bool} */
    private function createProject(int $ownerId, string $slug, ?string $taskShort = null): array
    {
        $taskShort ??= 'P' . str_pad((string)++$this->projectShortSequence, 8, '0', STR_PAD_LEFT);

        return $this->projectService->createProject(
            $ownerId,
            'Project ' . $slug,
            $slug,
            $taskShort,
        );
    }

    /** @param array{project: array<string, mixed>, isOwner: bool} $detail */
    private static function projectId(array $detail): int
    {
        return (int)$detail['project']['id'];
    }

    private function setStoredFieldValue(int $taskId, int $fieldId, string $value): void
    {
        $stored = $this->taskFieldValueEntityService->findOne($taskId, $fieldId);
        self::assertNotNull($stored);
        $stored->setValue($value);
        $this->taskFieldValueEntityService->update($stored);
    }
}

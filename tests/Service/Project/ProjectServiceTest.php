<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use DateTime;
use LogicException;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Persistence\ProjectTaskEntity;
use SmolCms\Data\Persistence\TaskEntity;
use SmolCms\Data\Persistence\TaskFieldValueEntity;
use SmolCms\Exception\BadRequestException;
use SmolCms\Service\DB\ProjectTaskEntityService;
use SmolCms\Service\DB\TaskEntityService;
use SmolCms\Service\DB\TaskFieldValueEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\Exception\ProjectConflictException;
use SmolCms\Service\Project\Exception\ProjectForbiddenException;
use SmolCms\Service\Project\Exception\ProjectNotFoundException;
use SmolCms\Service\Project\ProjectService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class ProjectServiceTest extends FunctionalTestCase
{
    #[Autowire]
    private ProjectService $projectService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private TaskEntityService $taskEntityService;

    #[Autowire]
    private ProjectTaskEntityService $projectTaskEntityService;

    #[Autowire]
    private TaskFieldValueEntityService $taskFieldValueEntityService;

    public function testCreateProjectCreatesDefaultStatesAndOwnerDetail(): void
    {
        $ownerId = $this->createUser('create-owner');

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
        $ownerId = $this->createUser('visibility-owner');
        $memberId = $this->createUser('visibility-member');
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
        $ownerId = $this->createUser('duplicate-owner');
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

    public function testRenameKeepsSlugAndTaskShortImmutable(): void
    {
        $ownerId = $this->createUser('rename-owner');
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
        $ownerId = $this->createUser('transfer-owner');
        $newOwnerId = $this->createUser('transfer-new-owner');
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
        $ownerId = $this->createUser('member-owner');
        $memberId = $this->createUser('member-member');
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
        $ownerId = $this->createUser('remove-owner');
        $memberId = $this->createUser('remove-member');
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
        $ownerId = $this->createUser('state-owner');
        $projectId = self::projectId($this->createProject($ownerId, 'state-project'));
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

        $task = $this->createTask('Reassign me', 5);
        $this->addTaskToProject($projectId, $task->getId(), $reviewId, 'SP-1');
        $remainingStates = $this->projectService->removeState(
            $ownerId,
            $projectId,
            $reviewId,
            $states['QA'],
        );

        self::assertNotContains($reviewId, array_column($remainingStates, 'id'));
        self::assertSame(
            $states['QA'],
            $this->projectTaskEntityService->findOne($projectId, self::requireId($task->getId()))?->getStateId(),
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
    }

    public function testFieldsSupportSelectOptionsAndCrud(): void
    {
        $ownerId = $this->createUser('field-owner');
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

        $task = $this->createTask('Field value holder', 2);
        $taskId = self::requireId($task->getId());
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

    public function testBoardOrdersColumnsAndPaginatesDoneTasks(): void
    {
        $ownerId = $this->createUser('board-owner');
        $projectId = self::projectId($this->createProject($ownerId, 'board-project'));
        $states = $this->stateIds($this->projectService->getStates($ownerId, $projectId));

        $sequence = 1;
        foreach ([3, 9, 5, 1, 10] as $priority) {
            $task = $this->createTask('Todo priority ' . $priority, $priority);
            $this->addTaskToProject($projectId, $task->getId(), $states['TODO'], 'BP-' . $sequence++);
        }

        $base = new DateTime('2026-01-01 10:00:00');
        $doneTaskIds = [];
        for ($index = 0; $index < 12; $index++) {
            $task = $this->createTask('Done task ' . $index, 5);
            $doneTaskIds[$index] = $task->getId();
            $this->addTaskToProject(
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
            $task = $this->createTask('Rejected task ' . $index, 5);
            $rejectedTaskIds[$index] = $task->getId();
            $this->addTaskToProject(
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
            array_column(array_column($board['columns'], 'state'), 'name'),
        );

        $todoColumn = $board['columns'][1];
        self::assertSame(5, $todoColumn['total']);
        self::assertFalse($todoColumn['hasMore']);
        self::assertSame([1, 3, 5, 9, 10], array_column($todoColumn['tasks'], 'priority'));

        $doneColumn = $board['columns'][4];
        self::assertSame(12, $doneColumn['total']);
        self::assertTrue($doneColumn['hasMore']);
        self::assertCount(10, $doneColumn['tasks']);
        self::assertSame(self::requireId($doneTaskIds[11]), $doneColumn['tasks'][0]['id']);
        self::assertSame($states['Done'], $doneColumn['tasks'][0]['stateId']);
        self::assertSame('BP-17', $doneColumn['tasks'][0]['projectIdValue']);

        $rejectedColumn = $board['columns'][5];
        self::assertSame(12, $rejectedColumn['total']);
        self::assertTrue($rejectedColumn['hasMore']);
        self::assertCount(10, $rejectedColumn['tasks']);
        self::assertSame(self::requireId($rejectedTaskIds[11]), $rejectedColumn['tasks'][0]['id']);
        self::assertSame($states['Rejected'], $rejectedColumn['tasks'][0]['stateId']);
        self::assertSame('BP-29', $rejectedColumn['tasks'][0]['projectIdValue']);

        $secondPage = $this->projectService->getBoard($ownerId, $projectId, 10, 10);
        self::assertCount(2, $secondPage['columns'][4]['tasks']);
        self::assertFalse($secondPage['columns'][4]['hasMore']);
        self::assertSame(self::requireId($doneTaskIds[1]), $secondPage['columns'][4]['tasks'][0]['id']);
        self::assertCount(2, $secondPage['columns'][5]['tasks']);
        self::assertFalse($secondPage['columns'][5]['hasMore']);
        self::assertSame(self::requireId($rejectedTaskIds[1]), $secondPage['columns'][5]['tasks'][0]['id']);

        $forbiddenUserId = $this->createUser('board-outsider');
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

    public function testBoardBreaksEqualPriorityTiesByTaskId(): void
    {
        $ownerId = $this->createUser('board-tie-owner');
        $projectId = self::projectId($this->createProject($ownerId, 'board-tie-project'));
        $states = $this->stateIds($this->projectService->getStates($ownerId, $projectId));

        $taskIds = [];
        foreach (['First tie', 'Second tie', 'Third tie'] as $index => $title) {
            $task = $this->createTask($title, 5);
            $taskIds[] = self::requireId($task->getId());
            $this->addTaskToProject(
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
        $ownerId = $this->createUser('board-filter-owner');
        $projectId = self::projectId($this->createProject($ownerId, 'board-filter-project'));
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

        $firstTaskId = self::requireId($this->createTask('Fix login bug', 3)->getId());
        $secondTaskId = self::requireId($this->createTask('Write docs', 4)->getId());
        $thirdTaskId = self::requireId($this->createTask('Unrelated chore', 5)->getId());
        $this->addTaskToProject($projectId, $firstTaskId, $states['TODO'], 'BF-1');
        $this->addTaskToProject($projectId, $secondTaskId, $states['TODO'], 'BF-2');
        $this->addTaskToProject($projectId, $thirdTaskId, $states['TODO'], 'BF-3');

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

    private function createUser(string $suffix): int
    {
        $loginName = 'project-service-' . $suffix;
        $this->loginUser($loginName, 'Project ' . $suffix);

        return self::requireId($this->userService->findOneByLoginName($loginName)?->getId());
    }

    /** @return array{project: array<string, mixed>, isOwner: bool} */
    private function createProject(int $ownerId, string $slug): array
    {
        return $this->projectService->createProject(
            $ownerId,
            'Project ' . $slug,
            $slug,
            'P' . strtoupper(bin2hex(random_bytes(2))),
        );
    }

    /** @param array{project: array<string, mixed>, isOwner: bool} $detail */
    private static function projectId(array $detail): int
    {
        return (int)$detail['project']['id'];
    }

    /** @param list<array{id: int, name: string, kind: string, position: int}> $states */
    private static function stateIds(array $states): array
    {
        $ids = [];
        foreach ($states as $state) {
            $ids[$state['name']] = $state['id'];
        }

        return $ids;
    }

    private function createTask(string $title, int $priority): TaskEntity
    {
        $now = new DateTime();
        $task = new TaskEntity(
            id: null,
            title: $title,
            description: '',
            priority: $priority,
            created: $now,
            updated: $now,
        );
        $this->taskEntityService->saveAsNew($task);

        return $task;
    }

    private function addTaskToProject(
        int $projectId,
        ?int $taskId,
        int $stateId,
        string $projectIdValue,
        ?DateTime $stateChangedAt = null,
    ): ProjectTaskEntity {
        $now = new DateTime();
        $membership = new ProjectTaskEntity(
            id: null,
            projectId: $projectId,
            taskId: self::requireId($taskId),
            stateId: $stateId,
            projectIdValue: $projectIdValue,
            sequence: (int)substr($projectIdValue, strrpos($projectIdValue, '-') + 1),
            added: $now,
            stateChangedAt: $stateChangedAt ?? $now,
        );
        $this->projectTaskEntityService->saveAsNew($membership);

        return $membership;
    }

    private static function requireId(?int $id): int
    {
        return $id ?? throw new LogicException('Expected an entity ID.');
    }
}

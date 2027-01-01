<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use DateTime;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Exception\BadRequestException;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Exception\ProjectTaskConflictException;
use SmolCms\Exception\ProjectTaskNotFoundException;
use SmolCms\Exception\ProjectTaskValidationException;
use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\DB\ProjectStateEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\UserFixtureTrait;

class TaskServiceTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    #[Autowire]
    private TaskService $taskService;

    #[Autowire]
    private ProjectEntityService $projectEntityService;

    #[Autowire]
    private ProjectStateEntityService $projectStateEntityService;

    #[Autowire]
    private UserService $userService;

    public function testCreateEmptyTaskUsesTheRequestedState(): void
    {
        $owner = $this->createUserFixture('task-empty-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'EMP', nextTaskNumber: 9);
        $projectId = $fixture['project']->getId();

        $detail = $this->taskService->createTask(
            $owner->getId(),
            '',
            '',
            1,
            [$projectId],
            initialStates: [$projectId => $fixture['states']['WIP']->getId()],
        );

        self::assertSame('', $detail['title']);
        self::assertSame('', $detail['description']);
        self::assertSame(1, $detail['priority']);
        self::assertSame(1, $detail['revision']);
        self::assertSame('EMP-9', $detail['projects'][0]['projectIdValue']);
        self::assertSame('WIP', $detail['projects'][0]['stateName']);
    }

    public function testCreateTaskAllocatesPerProjectIdsAndDefaultStates(): void
    {
        $owner = $this->createUserFixture('task-create-owner', 'Task Test User');
        $first = $this->createProjectFixture($owner->getId(), 'ALP', nextTaskNumber: 3, name: 'Alpha');
        $second = $this->createProjectFixture($owner->getId(), 'BET', nextTaskNumber: 7, name: 'Beta');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();
        $qaStateId = $first['states']['QA']->getId();

        $detail = $this->taskService->createTask(
            $owner->getId(),
            '  First task  ',
            'Task description',
            5,
            [$firstProjectId, $secondProjectId],
            initialStates: [$firstProjectId => $qaStateId],
        );

        self::assertSame('First task', $detail['title']);
        self::assertSame('Task description', $detail['description']);
        self::assertSame(5, $detail['priority']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $detail['created']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $detail['updated']);
        self::assertSame([], $detail['fieldValues']);
        self::assertSame([], $detail['dependencies']);
        self::assertSame([], $detail['dependents']);
        self::assertSame([], $detail['availableFields']);
        self::assertCount(2, $detail['projects']);

        $projectsBySlug = [];
        foreach ($detail['projects'] as $project) {
            $projectsBySlug[$project['slug']] = $project;
        }
        $firstMembership = $projectsBySlug[$first['project']->getSlug()];
        self::assertSame($firstProjectId, $firstMembership['projectId']);
        self::assertSame('Alpha', $firstMembership['projectName']);
        self::assertSame('ALP-3', $firstMembership['projectIdValue']);
        self::assertSame($qaStateId, $firstMembership['stateId']);
        self::assertContains($qaStateId, array_column($firstMembership['states'], 'id'));
        self::assertCount(6, $firstMembership['states']);
        self::assertSame('QA', $firstMembership['stateName']);
        self::assertSame('custom', $firstMembership['stateKind']);
        self::assertSame(3, $firstMembership['position']);

        $secondMembership = $projectsBySlug[$second['project']->getSlug()];
        self::assertSame('BET-7', $secondMembership['projectIdValue']);
        self::assertSame('TODO', $secondMembership['stateName']);
        self::assertSame('todo', $secondMembership['stateKind']);

        self::assertSame(4, $this->projectEntityService->findOneById($firstProjectId)?->getNextTaskNumber());
        self::assertSame(8, $this->projectEntityService->findOneById($secondProjectId)?->getNextTaskNumber());

        $secondTask = $this->taskService->createTask(
            $owner->getId(),
            'Second task',
            '',
            1,
            [$firstProjectId],
        );
        self::assertSame('ALP-4', $secondTask['projects'][0]['projectIdValue']);
    }

    public function testTaskRevisionStartsAtOneAndBumpsOnlyForPatchManagedWrites(): void
    {
        $owner = $this->createUserFixture('task-revision-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'REV');
        $secondFixture = $this->createProjectFixture($owner->getId(), 'RV2');
        $projectId = $fixture['project']->getId();
        $field = $this->createTaskFieldFixture($projectId, 'Notes', ProjectFieldType::TEXT);
        $blocker = $this->taskService->createTask($owner->getId(), 'Blocker', '', 5, [$projectId]);

        $task = $this->taskService->createTask(
            $owner->getId(),
            'Revision task',
            'Initial description',
            5,
            [$projectId],
            fieldValues: [$field->getId() => 'initial value'],
        );
        self::assertSame(1, $task['revision']);
        $taskId = $task['id'];

        $updated = $this->taskService->updateTask(
            $owner->getId(),
            $taskId,
            1,
            'Renamed task',
            'Changed description',
            7,
            [$field->getId() => 'changed value'],
        );
        self::assertSame(2, $updated['revision']);
        self::assertSame('Renamed task', $updated['title']);
        self::assertSame('Changed description', $updated['description']);
        self::assertSame(7, $updated['priority']);
        self::assertSame('changed value', $updated['fieldValues'][$field->getId()]);

        $searched = $this->taskService->search($owner->getId(), ['q' => 'Renamed task']);
        self::assertSame(2, $searched['tasks'][0]['revision']);
        self::assertSame(2, $this->taskService->getTask($owner->getId(), $taskId)['revision']);

        $stateUpdated = $this->taskService->updateState(
            $owner->getId(),
            $projectId,
            $taskId,
            $fixture['states']['WIP']->getId(),
        );
        self::assertSame(2, $stateUpdated['revision']);

        $withDependency = $this->taskService->addDependency(
            $owner->getId(),
            $taskId,
            $blocker['id'],
        );
        self::assertSame(2, $withDependency['revision']);

        $withProject = $this->taskService->addProject(
            $owner->getId(),
            $taskId,
            $secondFixture['project']->getId(),
        );
        self::assertSame(2, $withProject['revision']);
    }

    public function testStaleTaskUpdateIsRejectedWithoutWritingTaskOrFieldValues(): void
    {
        $owner = $this->createUserFixture('task-stale-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'STL');
        $projectId = $fixture['project']->getId();
        $field = $this->createTaskFieldFixture($projectId, 'Notes', ProjectFieldType::TEXT);

        $task = $this->taskService->createTask(
            $owner->getId(),
            'Original title',
            'Original description',
            5,
            [$projectId],
            fieldValues: [$field->getId() => 'original value'],
        );
        $taskId = $task['id'];
        $saved = $this->taskService->updateTask(
            $owner->getId(),
            $taskId,
            1,
            'Fresh title',
            'Fresh description',
            4,
            [$field->getId() => 'fresh value'],
        );
        self::assertSame(2, $saved['revision']);

        $this->assertThrowsConflict(
            fn() => $this->taskService->updateTask(
                $owner->getId(),
                $taskId,
                1,
                'Stale title',
                'Stale description',
                9,
                [$field->getId() => 'stale value'],
            ),
        );

        $current = $this->taskService->getTask($owner->getId(), $taskId);
        self::assertNotNull($current);
        self::assertSame(2, $current['revision']);
        self::assertSame('Fresh title', $current['title']);
        self::assertSame('Fresh description', $current['description']);
        self::assertSame(4, $current['priority']);
        self::assertSame('fresh value', $current['fieldValues'][$field->getId()]);
        self::assertSame($saved['updated'], $current['updated']);
    }

    public function testUpdateAllowsEmptyTitle(): void
    {
        $owner = $this->createUserFixture('task-empty-title-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'ETT');
        $projectId = $fixture['project']->getId();
        $task = $this->taskService->createTask($owner->getId(), 'Original title', '', 5, [$projectId]);
        $taskId = $task['id'];

        $cleared = $this->taskService->updateTask(
            $owner->getId(),
            $taskId,
            1,
            '   ',
            null,
            null,
            null,
        );
        self::assertSame('', $cleared['title']);
        self::assertSame(2, $cleared['revision']);

        $described = $this->taskService->updateTask(
            $owner->getId(),
            $taskId,
            2,
            null,
            'Description without a title',
            null,
            null,
        );
        self::assertSame('', $described['title']);
        self::assertSame('Description without a title', $described['description']);
        self::assertSame(3, $described['revision']);

        $this->assertThrowsValidation(
            fn() => $this->taskService->updateTask(
                $owner->getId(),
                $taskId,
                3,
                str_repeat('x', 256),
                null,
                null,
                null,
            ),
        );
        $current = $this->taskService->getTask($owner->getId(), $taskId);
        self::assertNotNull($current);
        self::assertSame('', $current['title']);
        self::assertSame(3, $current['revision']);
    }

    public function testNoOpAndEmptyFieldValuesDoNotBumpRevision(): void
    {
        $owner = $this->createUserFixture('task-noop-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'NOP');
        $projectId = $fixture['project']->getId();
        $field = $this->createTaskFieldFixture($projectId, 'Notes', ProjectFieldType::TEXT);

        $task = $this->taskService->createTask(
            $owner->getId(),
            'No-op task',
            '',
            5,
            [$projectId],
            fieldValues: [$field->getId() => 'kept value'],
        );
        $taskId = $task['id'];

        $withEmptyFieldValues = $this->taskService->updateTask(
            $owner->getId(),
            $taskId,
            1,
            null,
            null,
            null,
            [],
        );
        self::assertSame(1, $withEmptyFieldValues['revision']);
        self::assertSame($task['updated'], $withEmptyFieldValues['updated']);
        self::assertSame('kept value', $withEmptyFieldValues['fieldValues'][$field->getId()]);

        $withoutChanges = $this->taskService->updateTask(
            $owner->getId(),
            $taskId,
            1,
            null,
            null,
            null,
            null,
        );
        self::assertSame(1, $withoutChanges['revision']);
        self::assertSame($task['updated'], $withoutChanges['updated']);
        self::assertSame('No-op task', $withoutChanges['title']);

        $cleared = $this->taskService->updateTask(
            $owner->getId(),
            $taskId,
            1,
            null,
            null,
            null,
            [$field->getId() => null],
        );
        self::assertSame(2, $cleared['revision']);
        self::assertArrayNotHasKey($field->getId(), $cleared['fieldValues']);
    }

    public function testSecondSaveWithConsumedRevisionIsRejected(): void
    {
        $owner = $this->createUserFixture('task-second-save-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'SND');
        $projectId = $fixture['project']->getId();
        $task = $this->taskService->createTask($owner->getId(), 'First title', '', 5, [$projectId]);

        $first = $this->taskService->updateTask(
            $owner->getId(),
            $task['id'],
            1,
            'First save',
            null,
            null,
            null,
        );
        self::assertSame(2, $first['revision']);

        $this->assertThrowsConflict(
            fn() => $this->taskService->updateTask(
                $owner->getId(),
                $task['id'],
                1,
                'Second save',
                null,
                null,
                null,
            ),
        );

        $current = $this->taskService->getTask($owner->getId(), $task['id']);
        self::assertNotNull($current);
        self::assertSame(2, $current['revision']);
        self::assertSame('First save', $current['title']);
    }

    public function testVisibilityIsScopedToOwnedAndAssignedProjects(): void
    {
        $owner = $this->createUserFixture('task-visible-owner', 'Task Test User');
        $stranger = $this->createUserFixture('task-visible-stranger', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'VIS');
        $projectId = $fixture['project']->getId();

        $detail = $this->taskService->createTask(
            $owner->getId(),
            'Visible task',
            '',
            5,
            [$projectId],
        );
        $taskId = $detail['id'];

        self::assertNotNull($this->taskService->getTask($owner->getId(), $taskId));
        self::assertNull($this->taskService->getTask($stranger->getId(), $taskId));
        self::assertNull($this->taskService->updateTask($stranger->getId(), $taskId, 1, 'Nope', null, null, null));
        self::assertFalse($this->taskService->deleteTask($stranger->getId(), $taskId));
        self::assertSame(
            ['tasks' => [], 'page' => 1, 'perPage' => 25, 'total' => 0],
            $this->taskService->search($stranger->getId(), []),
        );
        $strangerProject = $this->createProjectFixture($stranger->getId(), 'OWN');
        $this->assertThrowsNotFound(
            fn() => $this->taskService->addProject($stranger->getId(), $taskId, $strangerProject['project']->getId()),
        );

        $this->addProjectMemberFixture($projectId, $stranger->getId());
        self::assertNotNull($this->taskService->getTask($stranger->getId(), $taskId));
        self::assertSame(1, $this->taskService->search($stranger->getId(), [])['total']);
    }

    public function testAddAndRemoveProjectKeepsFieldValuesAndRejectsLastRemoval(): void
    {
        $owner = $this->createUserFixture('task-membership-owner', 'Task Test User');
        $first = $this->createProjectFixture($owner->getId(), 'ONE', nextTaskNumber: 2);
        $second = $this->createProjectFixture($owner->getId(), 'TWO', nextTaskNumber: 9);
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();
        $field = $this->createTaskFieldFixture($firstProjectId, 'Notes', ProjectFieldType::TEXT);

        $task = $this->taskService->createTask(
            $owner->getId(),
            'Movable task',
            '',
            4,
            [$firstProjectId],
            fieldValues: [$field->getId() => 'kept value'],
        );
        $taskId = $task['id'];

        $withSecondProject = $this->taskService->addProject($owner->getId(), $taskId, $secondProjectId);
        self::assertCount(2, $withSecondProject['projects']);
        $secondMembership = $withSecondProject['projects'][1];
        self::assertSame('TWO-9', $secondMembership['projectIdValue']);
        self::assertSame('TODO', $secondMembership['stateName']);
        self::assertSame(10, $this->projectEntityService->findOneById($secondProjectId)?->getNextTaskNumber());
        $this->assertThrowsConflict(
            fn() => $this->taskService->addProject($owner->getId(), $taskId, $secondProjectId),
        );

        $afterRemoval = $this->taskService->removeProject($owner->getId(), $taskId, $firstProjectId);
        self::assertCount(1, $afterRemoval['projects']);
        self::assertSame($secondProjectId, $afterRemoval['projects'][0]['projectId']);
        self::assertSame([], $afterRemoval['fieldValues']);
        self::assertSame([], $afterRemoval['availableFields']);

        $this->assertThrowsConflict(
            fn() => $this->taskService->removeProject($owner->getId(), $taskId, $secondProjectId),
        );

        $readded = $this->taskService->addProject($owner->getId(), $taskId, $firstProjectId);
        self::assertCount(2, $readded['projects']);
        self::assertSame('ONE-3', $readded['projects'][1]['projectIdValue']);
        self::assertSame('kept value', $readded['fieldValues'][$field->getId()]);
        self::assertCount(1, $readded['availableFields']);
    }

    public function testDependenciesRejectCyclesSelfAndDuplicatesAndCanBeRemoved(): void
    {
        $owner = $this->createUserFixture('task-dependency-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'DEP');
        $projectId = $fixture['project']->getId();
        $first = $this->taskService->createTask($owner->getId(), 'First', '', 5, [$projectId]);
        $second = $this->taskService->createTask($owner->getId(), 'Second', '', 5, [$projectId]);
        $third = $this->taskService->createTask($owner->getId(), 'Third', '', 5, [$projectId]);

        $detail = $this->taskService->addDependency($owner->getId(), $first['id'], $second['id']);
        self::assertSame([$second['id']], array_column($detail['dependencies'], 'id'));
        self::assertSame('Second', $detail['dependencies'][0]['title']);
        self::assertSame([], $detail['dependents']);
        $dependencyProject = $detail['dependencies'][0]['projects'][0];
        self::assertSame($projectId, $dependencyProject['projectId']);
        self::assertSame($fixture['states']['TODO']->getId(), $dependencyProject['stateId']);
        self::assertSame('TODO', $dependencyProject['stateName']);
        self::assertSame('todo', $dependencyProject['stateKind']);

        $this->taskService->updateState(
            $owner->getId(),
            $projectId,
            $second['id'],
            $fixture['states']['WIP']->getId(),
        );
        $afterStateChange = $this->taskService->getTask($owner->getId(), $first['id']);
        $dependencyProject = $afterStateChange['dependencies'][0]['projects'][0];
        self::assertSame($fixture['states']['WIP']->getId(), $dependencyProject['stateId']);
        self::assertSame('WIP', $dependencyProject['stateName']);
        self::assertSame('wip', $dependencyProject['stateKind']);
        $blockerDetail = $this->taskService->getTask($owner->getId(), $second['id']);
        self::assertNotNull($blockerDetail);
        self::assertSame([$first['id']], array_column($blockerDetail['dependents'], 'id'));
        self::assertSame('First', $blockerDetail['dependents'][0]['title']);
        self::assertSame($projectId, $blockerDetail['dependents'][0]['projects'][0]['projectId']);
        $this->taskService->addDependency($owner->getId(), $second['id'], $third['id']);

        $this->assertThrowsConflict(
            fn() => $this->taskService->addDependency($owner->getId(), $third['id'], $first['id']),
        );
        $this->assertThrowsConflict(
            fn() => $this->taskService->addDependency($owner->getId(), $first['id'], $second['id']),
        );
        $this->assertThrowsConflict(
            fn() => $this->taskService->addDependency($owner->getId(), $first['id'], $first['id']),
        );

        $removed = $this->taskService->removeDependency($owner->getId(), $first['id'], $second['id']);
        self::assertSame([], $removed['dependencies']);
        self::assertSame([], $this->taskService->getTask($owner->getId(), $second['id'])['dependents']);
        $this->assertThrowsNotFound(
            fn() => $this->taskService->removeDependency($owner->getId(), $first['id'], $second['id']),
        );
        $readded = $this->taskService->addDependency($owner->getId(), $first['id'], $second['id']);
        self::assertSame([$second['id']], array_column($readded['dependencies'], 'id'));
    }

    public function testRelatedTaskSerializationIncludesDistinctMembershipStatesAndLaterReads(): void
    {
        $owner = $this->createUserFixture('task-related-state-owner', 'Task Test User');
        $first = $this->createProjectFixture($owner->getId(), 'RSA', name: 'Related state Alpha');
        $second = $this->createProjectFixture($owner->getId(), 'RSB', name: 'Related state Beta');
        $firstProjectId = IdTestUtils::requireId($first['project']->getId());
        $secondProjectId = IdTestUtils::requireId($second['project']->getId());
        $current = $this->taskService->createTask(
            $owner->getId(),
            'Current task',
            '',
            5,
            [$firstProjectId, $secondProjectId],
        );
        $related = $this->taskService->createTask(
            $owner->getId(),
            'Related task',
            '',
            5,
            [$firstProjectId, $secondProjectId],
        );
        $currentId = IdTestUtils::requireId($current['id']);
        $relatedId = IdTestUtils::requireId($related['id']);
        $this->taskService->addDependency($owner->getId(), $currentId, $relatedId);

        $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $relatedId,
            IdTestUtils::requireId($first['states']['Done']->getId()),
        );
        $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $currentId,
            IdTestUtils::requireId($first['states']['WIP']->getId()),
        );

        $assertMemberships = static function (array $relatedTask, array $expectedStates): void {
            $projects = array_column($relatedTask['projects'], null, 'projectId');
            self::assertCount(count($expectedStates), $projects);
            foreach ($expectedStates as $projectId => [$stateId, $stateName, $stateKind]) {
                self::assertArrayHasKey($projectId, $projects);
                $membership = $projects[$projectId];
                self::assertSame($projectId, $membership['projectId']);
                self::assertNotSame('', $membership['projectIdValue']);
                self::assertSame($stateId, $membership['stateId']);
                self::assertSame($stateName, $membership['stateName']);
                self::assertSame($stateKind, $membership['stateKind']);
            }
        };

        $currentDetail = $this->taskService->getTask($owner->getId(), $currentId);
        self::assertNotNull($currentDetail);
        self::assertSame([$relatedId], array_column($currentDetail['dependencies'], 'id'));
        $assertMemberships($currentDetail['dependencies'][0], [
            $firstProjectId => [IdTestUtils::requireId($first['states']['Done']->getId()), 'Done', 'done'],
            $secondProjectId => [IdTestUtils::requireId($second['states']['TODO']->getId()), 'TODO', 'todo'],
        ]);

        $relatedDetail = $this->taskService->getTask($owner->getId(), $relatedId);
        self::assertNotNull($relatedDetail);
        self::assertSame([$currentId], array_column($relatedDetail['dependents'], 'id'));
        $assertMemberships($relatedDetail['dependents'][0], [
            $firstProjectId => [IdTestUtils::requireId($first['states']['WIP']->getId()), 'WIP', 'wip'],
            $secondProjectId => [IdTestUtils::requireId($second['states']['TODO']->getId()), 'TODO', 'todo'],
        ]);

        $this->taskService->updateState(
            $owner->getId(),
            $secondProjectId,
            $relatedId,
            IdTestUtils::requireId($second['states']['Done']->getId()),
        );
        $this->taskService->updateState(
            $owner->getId(),
            $secondProjectId,
            $currentId,
            IdTestUtils::requireId($second['states']['QA']->getId()),
        );

        $laterCurrentDetail = $this->taskService->getTask($owner->getId(), $currentId);
        self::assertNotNull($laterCurrentDetail);
        $assertMemberships($laterCurrentDetail['dependencies'][0], [
            $firstProjectId => [IdTestUtils::requireId($first['states']['Done']->getId()), 'Done', 'done'],
            $secondProjectId => [IdTestUtils::requireId($second['states']['Done']->getId()), 'Done', 'done'],
        ]);
        $laterRelatedDetail = $this->taskService->getTask($owner->getId(), $relatedId);
        self::assertNotNull($laterRelatedDetail);
        $assertMemberships($laterRelatedDetail['dependents'][0], [
            $firstProjectId => [IdTestUtils::requireId($first['states']['WIP']->getId()), 'WIP', 'wip'],
            $secondProjectId => [IdTestUtils::requireId($second['states']['QA']->getId()), 'QA', 'custom'],
        ]);
    }

    public function testStateTransitionRequiresDoneDependenciesInSameProjectAndAllowsBackwards(): void
    {
        $owner = $this->createUserFixture('task-state-owner', 'Task Test User');
        $first = $this->createProjectFixture($owner->getId(), 'STA');
        $second = $this->createProjectFixture($owner->getId(), 'STB');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();

        $blocker = $this->taskService->createTask($owner->getId(), 'Blocker', '', 5, [$firstProjectId]);
        $blocked = $this->taskService->createTask(
            $owner->getId(),
            'Blocked',
            '',
            5,
            [$firstProjectId, $secondProjectId],
        );
        $this->taskService->addDependency($owner->getId(), $blocked['id'], $blocker['id']);

        $this->assertThrowsConflict(fn() => $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $blocked['id'],
            $first['states']['WIP']->getId(),
        ));
        $this->assertThrowsConflict(fn() => $this->taskService->updateState(
            $owner->getId(),
            $secondProjectId,
            $blocked['id'],
            $second['states']['WIP']->getId(),
        ));

        $doneBlocker = $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $blocker['id'],
            $first['states']['Done']->getId(),
        );
        self::assertSame('Done', $doneBlocker['projects'][0]['stateName']);
        $this->assertThrowsConflict(fn() => $this->taskService->updateState(
            $owner->getId(),
            $secondProjectId,
            $blocked['id'],
            $second['states']['WIP']->getId(),
        ));

        $rejectedBlocker = $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $blocker['id'],
            $first['states']['Rejected']->getId(),
        );
        self::assertSame('Rejected', $rejectedBlocker['projects'][0]['stateName']);
        $this->assertThrowsConflict(fn() => $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $blocked['id'],
            $first['states']['WIP']->getId(),
        ));
        $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $blocker['id'],
            $first['states']['Done']->getId(),
        );

        $inWip = $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $blocked['id'],
            $first['states']['WIP']->getId(),
        );
        self::assertSame('WIP', $inWip['projects'][0]['stateName']);
        $backToTodo = $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $blocked['id'],
            $first['states']['TODO']->getId(),
        );
        self::assertSame('TODO', $backToTodo['projects'][0]['stateName']);

        $withUnmetDependency = $this->taskService->createTask(
            $owner->getId(),
            'Backwards allowed',
            '',
            5,
            [$firstProjectId],
        );
        $unfinished = $this->taskService->createTask($owner->getId(), 'Unfinished', '', 5, [$firstProjectId]);
        $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $withUnmetDependency['id'],
            $first['states']['WIP']->getId(),
        );
        $this->taskService->addDependency($owner->getId(), $withUnmetDependency['id'], $unfinished['id']);
        $backwards = $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $withUnmetDependency['id'],
            $first['states']['TODO']->getId(),
        );
        self::assertSame('TODO', $backwards['projects'][0]['stateName']);
    }

    public function testWipTaskWithUnfinishedDependencyCannotMoveToLaterState(): void
    {
        $owner = $this->createUserFixture('task-wip-gate-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'WGT');
        $projectId = $fixture['project']->getId();

        $blocked = $this->taskService->createTask(
            $owner->getId(),
            'In progress',
            '',
            5,
            [$projectId],
            initialStates: [$projectId => $fixture['states']['WIP']->getId()],
        );
        $blocker = $this->taskService->createTask(
            $owner->getId(),
            'Unfinished blocker',
            '',
            5,
            [$projectId],
        );
        $this->taskService->addDependency($owner->getId(), $blocked['id'], $blocker['id']);

        foreach (['QA', 'Done'] as $stateName) {
            $this->assertThrowsConflict(fn() => $this->taskService->updateState(
                $owner->getId(),
                $projectId,
                $blocked['id'],
                $fixture['states'][$stateName]->getId(),
            ));
        }
        self::assertSame(
            'WIP',
            $this->taskService->getTask($owner->getId(), $blocked['id'])['projects'][0]['stateName'],
        );
    }

    public function testDoneTaskWithUnfinishedDependencyCannotMoveBackToWip(): void
    {
        $owner = $this->createUserFixture('task-done-gate-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'DGT');
        $projectId = $fixture['project']->getId();

        $done = $this->taskService->createTask($owner->getId(), 'Completed', '', 5, [$projectId]);
        $this->taskService->updateState(
            $owner->getId(),
            $projectId,
            $done['id'],
            $fixture['states']['Done']->getId(),
        );
        $blocker = $this->taskService->createTask(
            $owner->getId(),
            'Unfinished blocker',
            '',
            5,
            [$projectId],
        );
        $this->taskService->addDependency($owner->getId(), $done['id'], $blocker['id']);

        $this->assertThrowsConflict(fn() => $this->taskService->updateState(
            $owner->getId(),
            $projectId,
            $done['id'],
            $fixture['states']['WIP']->getId(),
        ));
        self::assertSame(
            'Done',
            $this->taskService->getTask($owner->getId(), $done['id'])['projects'][0]['stateName'],
        );
    }

    public function testCreateTaskInWipOrLaterStateRequiresDoneDependencies(): void
    {
        $owner = $this->createUserFixture('task-create-gate-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'CGT');
        $projectId = $fixture['project']->getId();
        $blocker = $this->taskService->createTask(
            $owner->getId(),
            'Unfinished blocker',
            '',
            5,
            [$projectId],
        );

        foreach (['WIP', 'QA', 'Done'] as $stateName) {
            $this->assertThrowsConflict(fn() => $this->taskService->createTask(
                $owner->getId(),
                'Blocked ' . $stateName,
                '',
                5,
                [$projectId],
                dependencyIds: [$blocker['id']],
                initialStates: [$projectId => $fixture['states'][$stateName]->getId()],
            ));
        }
        self::assertSame(1, $this->taskService->search($owner->getId(), [])['total']);
        self::assertSame(2, $this->projectEntityService->findOneById($projectId)?->getNextTaskNumber());

        $beforeWip = $this->taskService->createTask(
            $owner->getId(),
            'Before WIP',
            '',
            5,
            [$projectId],
            dependencyIds: [$blocker['id']],
        );
        self::assertSame('TODO', $beforeWip['projects'][0]['stateName']);

        $this->taskService->updateState(
            $owner->getId(),
            $projectId,
            $blocker['id'],
            $fixture['states']['Done']->getId(),
        );
        $created = $this->taskService->createTask(
            $owner->getId(),
            'Ready for WIP',
            '',
            5,
            [$projectId],
            dependencyIds: [$blocker['id']],
            initialStates: [$projectId => $fixture['states']['WIP']->getId()],
        );
        self::assertSame('WIP', $created['projects'][0]['stateName']);
        self::assertSame([$blocker['id']], array_column($created['dependencies'], 'id'));
    }

    public function testMissingWipStateIsRejectedOnCreateAndStateChangePaths(): void
    {
        $owner = $this->createUserFixture('task-no-wip-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'NWP');
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $wipStateId = IdTestUtils::requireId($fixture['states']['WIP']->getId());
        $doneState = $fixture['states']['Done'];
        $task = $this->taskService->createTask($owner->getId(), 'Existing task', '', 5, [$projectId]);
        $taskId = IdTestUtils::requireId($task['id']);

        self::assertTrue($this->projectStateEntityService->deleteOneForProject($projectId, $wipStateId));
        $doneStateId = IdTestUtils::requireId($doneState->getId());

        $this->assertThrows(
            InvalidStateException::class,
            fn() => $this->taskService->createTask($owner->getId(), 'No WIP', '', 5, [$projectId]),
        );
        $this->assertThrows(
            InvalidStateException::class,
            fn() => $this->taskService->updateState(
                $owner->getId(),
                $projectId,
                $taskId,
                $doneStateId,
            ),
        );
        $this->assertThrows(
            InvalidStateException::class,
            fn() => $this->taskService->assertDependenciesDoneForTransition(
                $projectId,
                $taskId,
                $doneState,
            ),
        );

        self::assertSame(1, $this->taskService->search($owner->getId(), [])['total']);
        $detail = $this->taskService->getTask($owner->getId(), $taskId);
        self::assertNotNull($detail);
        self::assertSame('TODO', $detail['projects'][0]['stateName']);
        self::assertNotContains($wipStateId, array_column($detail['projects'][0]['states'], 'id'));
        self::assertNull($this->projectStateEntityService->findOneForProject($projectId, $wipStateId));
    }

    public function testDynamicFieldsInheritAcrossProjectsAndValidateTypes(): void
    {
        $owner = $this->createUserFixture('task-fields-owner', 'Task Test User');
        $first = $this->createProjectFixture($owner->getId(), 'FLD');
        $second = $this->createProjectFixture($owner->getId(), 'FL2');
        $third = $this->createProjectFixture($owner->getId(), 'FL3');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();
        $thirdProjectId = $third['project']->getId();

        $text = $this->createTaskFieldFixture($firstProjectId, 'Summary', ProjectFieldType::TEXT);
        $number = $this->createTaskFieldFixture($firstProjectId, 'Amount', ProjectFieldType::NUMBER, position: 1);
        $date = $this->createTaskFieldFixture($firstProjectId, 'Due', ProjectFieldType::DATE, position: 2);
        $select = $this->createTaskFieldFixture(
            $firstProjectId,
            'Severity',
            ProjectFieldType::SELECT,
            ['Low', 'High'],
            position: 3,
        );
        $checkbox = $this->createTaskFieldFixture(
            $firstProjectId,
            'Approved',
            ProjectFieldType::CHECKBOX,
            position: 4,
        );
        $secondText = $this->createTaskFieldFixture($secondProjectId, 'Customer', ProjectFieldType::TEXT);
        $thirdText = $this->createTaskFieldFixture($thirdProjectId, 'Hidden', ProjectFieldType::TEXT);

        $task = $this->taskService->createTask(
            $owner->getId(),
            'Field task',
            '',
            5,
            [$firstProjectId, $secondProjectId],
            fieldValues: [
                $text->getId() => 'Hello',
                $number->getId() => 12.5,
                $date->getId() => '2026-12-06',
                $select->getId() => 'High',
                $checkbox->getId() => true,
                $secondText->getId() => 'Acme',
            ],
        );
        $taskId = $task['id'];

        self::assertSame('Hello', $task['fieldValues'][$text->getId()]);
        self::assertSame('12.5', $task['fieldValues'][$number->getId()]);
        self::assertSame('2026-12-06', $task['fieldValues'][$date->getId()]);
        self::assertSame('High', $task['fieldValues'][$select->getId()]);
        self::assertSame('1', $task['fieldValues'][$checkbox->getId()]);
        self::assertSame('Acme', $task['fieldValues'][$secondText->getId()]);
        self::assertCount(6, $task['availableFields']);
        $severityField = ($task['availableFields']
            |> array_filter(?, static fn(array $field): bool => $field['id'] === $select->getId())
            |> array_values(...))[0];
        self::assertSame(['Low', 'High'], $severityField['options']);
        self::assertFalse($severityField['required']);

        $invalidValues = [
            [$number->getId() => 'not-a-number'],
            [$date->getId() => '2026-02-30'],
            [$select->getId() => 'Critical'],
            [$checkbox->getId() => 2],
            [$text->getId() => str_repeat('x', 1001)],
            [$thirdText->getId() => 'not available'],
        ];
        foreach ($invalidValues as $invalidValue) {
            $this->assertThrowsValidation(
                fn() => $this->taskService->updateTask(
                    $owner->getId(),
                    $taskId,
                    1,
                    null,
                    null,
                    null,
                    $invalidValue,
                ),
            );
        }

        $updated = $this->taskService->updateTask(
            $owner->getId(),
            $taskId,
            1,
            'Updated field task',
            null,
            7,
            [$number->getId() => '99', $text->getId() => null],
        );
        self::assertSame(2, $updated['revision']);
        self::assertSame('Updated field task', $updated['title']);
        self::assertSame(7, $updated['priority']);
        self::assertSame('99', $updated['fieldValues'][$number->getId()]);
        self::assertArrayNotHasKey($text->getId(), $updated['fieldValues']);
    }

    public function testDuplicateNormalizedFieldKeysUseLastValueOnCreateAndUpdate(): void
    {
        $owner = $this->createUserFixture('task-field-keys-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'FKY');
        $projectId = $fixture['project']->getId();
        $text = $this->createTaskFieldFixture($projectId, 'Summary', ProjectFieldType::TEXT);
        $fieldId = IdTestUtils::requireId($text->getId());
        $leadingZeroKey = '0' . $fieldId;

        $perturbedKeyTask = $this->taskService->createTask(
            $owner->getId(),
            'Perturbed key task',
            '',
            5,
            [$projectId],
            fieldValues: [$leadingZeroKey => 'perturbed'],
        );
        self::assertSame([$fieldId => 'perturbed'], $perturbedKeyTask['fieldValues']);

        $task = $this->taskService->createTask(
            $owner->getId(),
            'Duplicate key task',
            '',
            5,
            [$projectId],
            fieldValues: [
                $fieldId => 'first',
                $leadingZeroKey => 'last',
            ],
        );
        self::assertSame([$fieldId => 'last'], $task['fieldValues']);
        $taskId = $task['id'];

        $restored = $this->taskService->updateTask(
            $owner->getId(),
            $taskId,
            1,
            null,
            null,
            null,
            [
                $fieldId => null,
                $leadingZeroKey => 'restored',
            ],
        );
        self::assertSame('restored', $restored['fieldValues'][$fieldId]);

        $cleared = $this->taskService->updateTask(
            $owner->getId(),
            $taskId,
            2,
            null,
            null,
            null,
            [
                $leadingZeroKey => 'ignored',
                $fieldId => null,
            ],
        );
        self::assertArrayNotHasKey($fieldId, $cleared['fieldValues']);

        $updated = $this->taskService->updateTask(
            $owner->getId(),
            $taskId,
            3,
            null,
            null,
            null,
            [$leadingZeroKey => 'again'],
        );
        self::assertSame('again', $updated['fieldValues'][$fieldId]);

        $this->assertThrowsValidation(
            fn() => $this->taskService->updateTask(
                $owner->getId(),
                $taskId,
                4,
                null,
                null,
                null,
                [
                    $leadingZeroKey => 'kept',
                    'not-a-field' => 'invalid',
                ],
            ),
        );
        self::assertSame(
            'again',
            $this->taskService->getTask($owner->getId(), $taskId)['fieldValues'][$fieldId],
        );
    }

    public function testNormalizationRejectsOverflowWhitespaceAndZeroIdentifiers(): void
    {
        $owner = $this->createUserFixture('task-invalid-ids-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'IVD');
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $field = $this->createTaskFieldFixture($projectId, 'Summary', ProjectFieldType::TEXT);
        $fieldId = IdTestUtils::requireId($field->getId());
        $todoStateId = IdTestUtils::requireId($fixture['states']['TODO']->getId());

        $leadingZeroTask = $this->taskService->createTask(
            $owner->getId(),
            'Leading zero IDs',
            '',
            5,
            ['000' . $projectId],
            fieldValues: ['000' . $fieldId => 'value'],
            initialStates: ['000' . $projectId => $todoStateId],
        );
        self::assertSame($projectId, $leadingZeroTask['projects'][0]['projectId']);
        self::assertSame([$fieldId => 'value'], $leadingZeroTask['fieldValues']);

        $maximum = (string)PHP_INT_MAX;
        $overflow = str_repeat('9', strlen($maximum) + 1);
        foreach ([
            $overflow,
            substr($maximum, 0, -1) . '8',
            ' ' . $projectId,
            $projectId . ' ',
            '0',
            '-1',
        ] as $invalidProjectId) {
            $this->assertThrowsValidation(fn() => $this->taskService->createTask(
                $owner->getId(),
                'Invalid project ID',
                '',
                5,
                [$invalidProjectId],
            ));
        }
        $this->assertThrowsValidation(fn() => $this->taskService->createTask(
            $owner->getId(),
            'Invalid initial state key',
            '',
            5,
            [$projectId],
            initialStates: [' ' . $projectId => $todoStateId],
        ));
        $this->assertThrowsValidation(fn() => $this->taskService->createTask(
            $owner->getId(),
            'Invalid initial state value',
            '',
            5,
            [$projectId],
            initialStates: [$projectId => $overflow],
        ));
        foreach ([$overflow, ' ' . $fieldId, $fieldId . ' ', '0', '-1'] as $invalidFieldId) {
            $this->assertThrowsValidation(fn() => $this->taskService->updateTask(
                $owner->getId(),
                $leadingZeroTask['id'],
                1,
                null,
                null,
                null,
                [$invalidFieldId => 'value'],
            ));
        }
        foreach ([
            ['page' => $overflow],
            ['perPage' => $overflow],
            ['page' => '0'],
            ['perPage' => '000'],
        ] as $invalidPagination) {
            $this->assertThrowsValidation(fn() => $this->taskService->search(
                $owner->getId(),
                $invalidPagination,
            ));
        }
    }

    public function testSearchFiltersAndPagination(): void
    {
        $owner = $this->createUserFixture('task-search-owner', 'Task Test User');
        $first = $this->createProjectFixture($owner->getId(), 'SRA');
        $second = $this->createProjectFixture($owner->getId(), 'SRB');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();

        $firstTask = $this->taskService->createTask($owner->getId(), 'Fix login bug', '', 2, [$firstProjectId]);
        $secondTask = $this->taskService->createTask($owner->getId(), 'Fix logout bug', '', 8, [$firstProjectId]);
        $thirdTask = $this->taskService->createTask(
            $owner->getId(),
            'Write docs',
            '',
            5,
            [$secondProjectId],
            initialStates: [$secondProjectId => $second['states']['QA']->getId()],
        );
        $this->taskService->createTask($owner->getId(), 'Other work', '', 1, [$secondProjectId]);
        $this->taskService->updateState(
            $owner->getId(),
            $firstProjectId,
            $firstTask['id'],
            $first['states']['WIP']->getId(),
        );

        $byTitle = $this->taskService->search($owner->getId(), ['q' => 'login']);
        self::assertSame([$firstTask['id']], array_column($byTitle['tasks'], 'id'));
        self::assertSame(1, $byTitle['total']);
        self::assertSame(1, $byTitle['page']);
        self::assertSame(25, $byTitle['perPage']);

        $byProject = $this->taskService->search($owner->getId(), ['projectId' => $firstProjectId]);
        self::assertSame(2, $byProject['total']);
        self::assertSame(
            [$secondTask['id'], $firstTask['id']],
            array_column($byProject['tasks'], 'id'),
        );

        $byProjectIdValue = $this->taskService->search($owner->getId(), [
            'projectIdValue' => $firstTask['projects'][0]['projectIdValue'],
        ]);
        self::assertSame([$firstTask['id']], array_column($byProjectIdValue['tasks'], 'id'));
        self::assertSame(1, $byProjectIdValue['total']);

        $byStateId = $this->taskService->search($owner->getId(), [
            'stateId' => $first['states']['WIP']->getId(),
            'projectId' => $firstProjectId,
        ]);
        self::assertSame([$firstTask['id']], array_column($byStateId['tasks'], 'id'));

        $byStateName = $this->taskService->search($owner->getId(), ['state' => 'qa']);
        self::assertSame([$thirdTask['id']], array_column($byStateName['tasks'], 'id'));

        $byPriority = $this->taskService->search($owner->getId(), ['priorityMin' => 5, 'priorityMax' => 8]);
        self::assertSame(2, $byPriority['total']);
        self::assertSame([$thirdTask['id'], $secondTask['id']], array_column($byPriority['tasks'], 'id'));

        $today = (new DateTime())->format('Y-m-d');
        $byDate = $this->taskService->search($owner->getId(), [
            'createdFrom' => $today,
            'createdTo' => $today,
        ]);
        self::assertSame(4, $byDate['total']);
        self::assertSame(0, $this->taskService->search(
            $owner->getId(),
            ['createdFrom' => '2999-01-01'],
        )['total']);
        self::assertSame(0, $this->taskService->search(
            $owner->getId(),
            ['createdTo' => '2000-01-01'],
        )['total']);

        $firstPage = $this->taskService->search($owner->getId(), ['page' => 1, 'perPage' => 2]);
        self::assertCount(2, $firstPage['tasks']);
        self::assertSame(4, $firstPage['total']);
        $secondPage = $this->taskService->search($owner->getId(), ['page' => 2, 'perPage' => 2]);
        self::assertCount(2, $secondPage['tasks']);
        self::assertSame(
            [],
            array_column($firstPage['tasks'], 'id')
                |> array_intersect(?, array_column($secondPage['tasks'], 'id')),
        );
        self::assertSame(4, $this->taskService->search($owner->getId(), ['page' => 3, 'perPage' => 2])['total']);
        self::assertSame([], $this->taskService->search($owner->getId(), ['page' => 3, 'perPage' => 2])['tasks']);
    }

    public function testSearchFiltersByCustomFields(): void
    {
        $owner = $this->createUserFixture('task-search-field-owner', 'Task Test User');
        $first = $this->createProjectFixture($owner->getId(), 'SFC');
        $second = $this->createProjectFixture($owner->getId(), 'SFD');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();
        $summary = $this->createTaskFieldFixture($firstProjectId, 'Summary', ProjectFieldType::TEXT);
        $severity = $this->createTaskFieldFixture(
            $firstProjectId,
            'Severity',
            ProjectFieldType::SELECT,
            ['High', 'Low'],
        );
        $estimate = $this->createTaskFieldFixture($firstProjectId, 'Estimate', ProjectFieldType::NUMBER);
        $otherField = $this->createTaskFieldFixture($secondProjectId, 'Other', ProjectFieldType::TEXT);

        $matching = $this->taskService->createTask(
            $owner->getId(),
            'Matching task',
            '',
            5,
            [$firstProjectId],
            fieldValues: [
                $summary->getId() => 'Needle value',
                $severity->getId() => 'High',
                $estimate->getId() => '5',
            ],
        );
        $this->taskService->createTask(
            $owner->getId(),
            'Other task',
            '',
            5,
            [$firstProjectId],
            fieldValues: [
                $summary->getId() => 'Other value',
                $severity->getId() => 'Low',
                $estimate->getId() => '10',
            ],
        );

        $byText = $this->taskService->search($owner->getId(), [
            'projectId' => $firstProjectId,
            'fieldValues' => [$summary->getId() => 'needle'],
        ]);
        self::assertSame([$matching['id']], array_column($byText['tasks'], 'id'));

        $bySelect = $this->taskService->search($owner->getId(), [
            'projectId' => $firstProjectId,
            'fieldValues' => [$severity->getId() => 'High'],
        ]);
        self::assertSame([$matching['id']], array_column($bySelect['tasks'], 'id'));

        $byNumber = $this->taskService->search($owner->getId(), [
            'projectId' => $firstProjectId,
            'fieldValues' => [$estimate->getId() => '5.0'],
        ]);
        self::assertSame([$matching['id']], array_column($byNumber['tasks'], 'id'));

        $combined = $this->taskService->search($owner->getId(), [
            'projectId' => $firstProjectId,
            'fieldValues' => [
                $summary->getId() => 'needle',
                $severity->getId() => 'High',
            ],
        ]);
        self::assertSame([$matching['id']], array_column($combined['tasks'], 'id'));

        $this->assertThrows(
            BadRequestException::class,
            fn() => $this->taskService->search($owner->getId(), [
                'projectId' => $firstProjectId,
                'fieldValues' => [$otherField->getId() => 'value'],
            ]),
        );
        $this->assertThrowsValidation(
            fn() => $this->taskService->search($owner->getId(), [
                'fieldValues' => [$summary->getId() => 'needle'],
            ]),
        );
    }

    public function testSearchMatchesUnicodeCaseInsensitivelyForTitlesAndTextFields(): void
    {
        $owner = $this->createUserFixture('task-unicode-search-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'UNI');
        $projectId = $fixture['project']->getId();
        $summary = $this->createTaskFieldFixture($projectId, 'Summary', ProjectFieldType::TEXT);

        $umlautTask = $this->taskService->createTask(
            $owner->getId(),
            'Ärger im System',
            '',
            5,
            [$projectId],
            fieldValues: [$summary->getId() => 'Éclair Überraschung'],
        );
        $esszettTask = $this->taskService->createTask(
            $owner->getId(),
            'Straße nach Hause',
            '',
            5,
            [$projectId],
            fieldValues: [$summary->getId() => 'GROSSE Straße'],
        );
        $literalTask = $this->taskService->createTask(
            $owner->getId(),
            '100%_sicher richtig',
            '',
            5,
            [$projectId],
            fieldValues: [$summary->getId() => '100%_notiert'],
        );
        $this->taskService->createTask(
            $owner->getId(),
            '1000X sicher falsch',
            '',
            5,
            [$projectId],
            fieldValues: [$summary->getId() => '100Xnotiert'],
        );

        foreach (['ärger', 'ÄRGER', 'im sys'] as $query) {
            $result = $this->taskService->search($owner->getId(), ['q' => $query]);
            self::assertSame([$umlautTask['id']], array_column($result['tasks'], 'id'), $query);
            self::assertSame(1, $result['total'], $query);
        }
        self::assertSame(
            [$esszettTask['id']],
            array_column($this->taskService->search($owner->getId(), ['q' => 'STRASSE'])['tasks'], 'id'),
        );
        self::assertSame(
            [$literalTask['id']],
            array_column($this->taskService->search($owner->getId(), ['q' => '100%_'])['tasks'], 'id'),
        );

        foreach (['éclair', 'ÉCLAIR', 'überraschung', 'ÜBERRASCHUNG'] as $filter) {
            $result = $this->taskService->search($owner->getId(), [
                'projectId' => $projectId,
                'fieldValues' => [$summary->getId() => $filter],
            ]);
            self::assertSame([$umlautTask['id']], array_column($result['tasks'], 'id'), $filter);
            self::assertSame(1, $result['total'], $filter);
        }
        self::assertSame(
            [$esszettTask['id']],
            array_column($this->taskService->search($owner->getId(), [
                'projectId' => $projectId,
                'fieldValues' => [$summary->getId() => 'grosse strasse'],
            ])['tasks'], 'id'),
        );
        self::assertSame(
            [$literalTask['id']],
            array_column($this->taskService->search($owner->getId(), [
                'projectId' => $projectId,
                'fieldValues' => [$summary->getId() => '100%_'],
            ])['tasks'], 'id'),
        );
    }

    public function testTaskDetailHidesRelatedTasksFromInvisibleProjects(): void
    {
        $owner = $this->createUserFixture('task-hidden-related-owner', 'Task Test User');
        $member = $this->createUserFixture('task-hidden-related-member', 'Task Test User');
        $visible = $this->createProjectFixture($owner->getId(), 'HDV');
        $hidden = $this->createProjectFixture($owner->getId(), 'HDH');
        $visibleProjectId = $visible['project']->getId();
        $hiddenProjectId = $hidden['project']->getId();
        $this->addProjectMemberFixture($visibleProjectId, $member->getId());

        $visibleTask = $this->taskService->createTask($owner->getId(), 'Visible task', '', 5, [$visibleProjectId]);
        $hiddenDependency = $this->taskService->createTask(
            $owner->getId(),
            'Hidden dependency title',
            '',
            5,
            [$hiddenProjectId],
        );
        $hiddenDependent = $this->taskService->createTask(
            $owner->getId(),
            'Hidden dependent title',
            '',
            5,
            [$hiddenProjectId],
        );
        $this->taskService->addDependency($owner->getId(), $visibleTask['id'], $hiddenDependency['id']);
        $this->taskService->addDependency($owner->getId(), $hiddenDependent['id'], $visibleTask['id']);

        $ownerDetail = $this->taskService->getTask($owner->getId(), $visibleTask['id']);
        self::assertNotNull($ownerDetail);
        self::assertSame([$hiddenDependency['id']], array_column($ownerDetail['dependencies'], 'id'));
        self::assertSame([$hiddenDependent['id']], array_column($ownerDetail['dependents'], 'id'));
        self::assertSame(0, $ownerDetail['hiddenDependencyCount']);

        $memberDetail = $this->taskService->getTask($member->getId(), $visibleTask['id']);
        self::assertNotNull($memberDetail);
        self::assertSame([], $memberDetail['dependencies']);
        self::assertSame([], $memberDetail['dependents']);
        self::assertSame(1, $memberDetail['hiddenDependencyCount']);
        $encodedMemberDetail = json_encode($memberDetail, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Hidden dependency title', $encodedMemberDetail);

        $this->assertThrowsConflict(fn() => $this->taskService->updateState(
            $member->getId(),
            $visibleProjectId,
            $visibleTask['id'],
            IdTestUtils::requireId($visible['states']['WIP']->getId()),
        ));
    }

    public function testTaskDetailAndSearchHideFieldValuesFromInvisibleProjects(): void
    {
        $owner = $this->createUserFixture('task-hidden-field-owner', 'Task Test User');
        $member = $this->createUserFixture('task-hidden-field-member', 'Task Test User');
        $visible = $this->createProjectFixture($owner->getId(), 'HFV');
        $hidden = $this->createProjectFixture($owner->getId(), 'HFH');
        $visibleProjectId = $visible['project']->getId();
        $hiddenProjectId = $hidden['project']->getId();
        $this->addProjectMemberFixture($visibleProjectId, $member->getId());
        $visibleField = $this->createTaskFieldFixture($visibleProjectId, 'Visible', ProjectFieldType::TEXT);
        $hiddenField = $this->createTaskFieldFixture($hiddenProjectId, 'Hidden', ProjectFieldType::TEXT);

        $visibleTask = $this->taskService->createTask(
            $owner->getId(),
            'Visible field task',
            '',
            5,
            [$visibleProjectId],
            fieldValues: [$visibleField->getId() => 'visible value'],
        );
        $sharedTask = $this->taskService->createTask(
            $owner->getId(),
            'Shared field task',
            '',
            5,
            [$visibleProjectId, $hiddenProjectId],
            fieldValues: [
                $visibleField->getId() => 'shared visible value',
                $hiddenField->getId() => 'hidden value',
            ],
        );

        $ownerShared = $this->taskService->getTask($owner->getId(), $sharedTask['id']);
        self::assertSame('hidden value', $ownerShared['fieldValues'][$hiddenField->getId()]);

        $memberShared = $this->taskService->getTask($member->getId(), $sharedTask['id']);
        self::assertNotNull($memberShared);
        self::assertCount(1, $memberShared['projects']);
        self::assertSame($visibleProjectId, $memberShared['projects'][0]['projectId']);
        self::assertSame(
            [$visibleField->getId() => 'shared visible value'],
            $memberShared['fieldValues'],
        );
        self::assertSame([$visibleField->getId()], array_column($memberShared['availableFields'], 'id'));

        $memberVisible = $this->taskService->getTask($member->getId(), $visibleTask['id']);
        self::assertNotNull($memberVisible);
        self::assertSame(
            [$visibleField->getId() => 'visible value'],
            $memberVisible['fieldValues'],
        );

        $search = $this->taskService->search($member->getId(), []);
        $tasksById = [];
        foreach ($search['tasks'] as $task) {
            $tasksById[$task['id']] = $task;
        }
        self::assertArrayHasKey($visibleTask['id'], $tasksById);
        self::assertArrayHasKey($sharedTask['id'], $tasksById);
        self::assertSame(
            [$visibleField->getId() => 'visible value'],
            $tasksById[$visibleTask['id']]['fieldValues'],
        );
        self::assertSame(
            [$visibleField->getId() => 'shared visible value'],
            $tasksById[$sharedTask['id']]['fieldValues'],
        );
    }

    public function testResolveTaskIdSupportsNumericAndRequestedVisibleProjectIds(): void
    {
        $owner = $this->createUserFixture('task-resolve-owner', 'Task Test User');
        $member = $this->createUserFixture('task-resolve-member', 'Task Test User');
        $stranger = $this->createUserFixture('task-resolve-stranger', 'Task Test User');
        $visible = $this->createProjectFixture($owner->getId(), 'RVP', nextTaskNumber: 2);
        $hidden = $this->createProjectFixture($owner->getId(), 'RHP', nextTaskNumber: 4);
        $visibleProjectId = IdTestUtils::requireId($visible['project']->getId());
        $hiddenProjectId = IdTestUtils::requireId($hidden['project']->getId());
        $this->addProjectMemberFixture($visibleProjectId, $member->getId());
        $shared = $this->taskService->createTask(
            $owner->getId(),
            'Shared resolve task',
            '',
            5,
            [$visibleProjectId, $hiddenProjectId],
        );
        $taskId = IdTestUtils::requireId($shared['id']);

        foreach ([$owner, $member] as $actor) {
            self::assertSame($taskId, $this->taskService->resolveTaskId($actor->getId(), $taskId));
            self::assertSame($taskId, $this->taskService->resolveTaskId($actor->getId(), (string)$taskId));
            self::assertSame($taskId, $this->taskService->resolveTaskId($actor->getId(), 'RVP-2'));
            self::assertSame($taskId, $this->taskService->resolveTaskId($actor->getId(), 'rvp-2'));
        }
        self::assertSame($taskId, $this->taskService->resolveTaskId($owner->getId(), 'RHP-4'));
        self::assertNull($this->taskService->resolveTaskId($member->getId(), 'RHP-4'));
        self::assertNull($this->taskService->resolveTaskId($stranger->getId(), 'RVP-2'));
        self::assertNull($this->taskService->resolveTaskId($stranger->getId(), 'RHP-4'));
        self::assertSame($taskId, $this->taskService->resolveTaskId($stranger->getId(), $taskId));
        self::assertNull($this->taskService->getTask($stranger->getId(), $taskId));

        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 1);
        foreach ([
            0,
            -1,
            '0',
            '000',
            'abc',
            'RVP-',
            'RVP-0',
            'RVP-02',
            'RVP-1.2',
            'RVP-999',
            'RVP-' . $overflow,
            $overflow,
        ] as $identifier) {
            self::assertNull(
                $this->taskService->resolveTaskId($owner->getId(), is_int($identifier) ? $identifier : (string)$identifier),
                var_export($identifier, true),
            );
        }
    }

    public function testCreateTaskResolvesProjectIdDependenciesWithRequestedVisibility(): void
    {
        $owner = $this->createUserFixture('task-dep-id-owner', 'Task Test User');
        $member = $this->createUserFixture('task-dep-id-member', 'Task Test User');
        $visible = $this->createProjectFixture($owner->getId(), 'DVP', nextTaskNumber: 3);
        $hidden = $this->createProjectFixture($owner->getId(), 'DHP', nextTaskNumber: 5);
        $visibleProjectId = IdTestUtils::requireId($visible['project']->getId());
        $hiddenProjectId = IdTestUtils::requireId($hidden['project']->getId());
        $this->addProjectMemberFixture($visibleProjectId, $member->getId());
        $blocker = $this->taskService->createTask(
            $owner->getId(),
            'Visible blocker',
            '',
            5,
            [$visibleProjectId, $hiddenProjectId],
        );
        $blockerId = IdTestUtils::requireId($blocker['id']);

        $created = $this->taskService->createTask(
            $owner->getId(),
            'Depends by Project ID',
            '',
            5,
            [$visibleProjectId],
            dependencyIds: ['dvp-3', 'DHP-5'],
        );
        self::assertSame([$blockerId], array_column($created['dependencies'], 'id'));

        $memberCreated = $this->taskService->createTask(
            $member->getId(),
            'Member depends by Project ID',
            '',
            5,
            [$visibleProjectId],
            dependencyIds: ['DVP-3'],
        );
        self::assertSame([$blockerId], array_column($memberCreated['dependencies'], 'id'));

        $countBefore = $this->taskService->search($owner->getId(), [])['total'];
        $this->assertThrowsNotFound(fn() => $this->taskService->createTask(
            $member->getId(),
            'Hidden dependency',
            '',
            5,
            [$visibleProjectId],
            dependencyIds: ['DHP-5'],
        ));
        $this->assertThrowsNotFound(fn() => $this->taskService->createTask(
            $owner->getId(),
            'Unknown dependency',
            '',
            5,
            [$visibleProjectId],
            dependencyIds: ['DVP-999'],
        ));
        foreach (['abc', 'DVP-03', '0', '-1', str_repeat('9', strlen((string)PHP_INT_MAX) + 1)] as $malformed) {
            $this->assertThrowsValidation(fn() => $this->taskService->createTask(
                $owner->getId(),
                'Malformed dependency',
                '',
                5,
                [$visibleProjectId],
                dependencyIds: [$malformed],
            ));
        }
        self::assertSame($countBefore, $this->taskService->search($owner->getId(), [])['total']);
    }

    private function assertThrowsValidation(callable $operation): void
    {
        $this->assertThrows(ProjectTaskValidationException::class, $operation);
    }

    private function assertThrowsConflict(callable $operation): void
    {
        $this->assertThrows(ProjectTaskConflictException::class, $operation);
    }

    private function assertThrowsNotFound(callable $operation): void
    {
        $this->assertThrows(ProjectTaskNotFoundException::class, $operation);
    }

}

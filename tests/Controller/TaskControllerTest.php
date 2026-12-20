<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use ReflectionProperty;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\DB\TaskDependencyEntityService;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;

class TaskControllerTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private SessionEntityService $sessionEntityService;

    #[Autowire]
    private TaskDependencyEntityService $taskDependencyEntityService;

    #[Autowire]
    private RequestIdentityService $requestIdentityService;

    public function testAllTaskEndpointsRequireAuthentication(): void
    {
        $routes = [
            [HttpMethod::POST, '/api/projects/tasks'],
            [HttpMethod::GET, '/api/projects/tasks/search'],
            [HttpMethod::GET, '/api/projects/tasks/suggest'],
            [HttpMethod::GET, '/api/projects/tasks/1'],
            [HttpMethod::PATCH, '/api/projects/tasks/1'],
            [HttpMethod::DELETE, '/api/projects/tasks/1'],
            [HttpMethod::POST, '/api/projects/tasks/1/projects'],
            [HttpMethod::POST, '/api/projects/tasks/1/projects/remove'],
            [HttpMethod::POST, '/api/projects/tasks/1/dependencies'],
            [HttpMethod::POST, '/api/projects/tasks/1/dependencies/remove'],
            [HttpMethod::POST, '/api/projects/1/tasks/1/state'],
            [HttpMethod::GET, '/api/projects/tasks/1/comments'],
            [HttpMethod::POST, '/api/projects/tasks/1/comments'],
            [HttpMethod::PATCH, '/api/projects/tasks/1/comments/1'],
            [HttpMethod::DELETE, '/api/projects/tasks/1/comments/1'],
            [HttpMethod::POST, '/api/projects/tasks/1/comments/1/decision'],
        ];

        foreach ($routes as [$method, $path]) {
            $response = $this->simulateApiRequest($method, $path, []);
            self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus(), $path);
            self::assertNull($response->getContent(), $path);
        }
    }

    public function testCreateEmptyTaskInRequestedState(): void
    {
        $ownerId = $this->loginTaskUser('empty');
        $fixture = $this->createProjectFixture($ownerId, 'EPT', nextTaskNumber: 3);
        $projectId = $fixture['project']->getId();

        $response = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
            'title' => '',
            'priority' => 1,
            'projectIds' => [$projectId],
            'initialStates' => [$projectId => $fixture['states']['WIP']->getId()],
        ]);

        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        $detail = $this->decode($response);
        self::assertSame('', $detail['title']);
        self::assertSame(1, $detail['priority']);
        self::assertSame('EPT-3', $detail['projects'][0]['projectIdValue']);
        self::assertSame('WIP', $detail['projects'][0]['stateName']);
    }

    public function testCreateAndGetReturnBoardCompatibleDetailAndMalformedIdsAreNotFound(): void
    {
        $ownerId = $this->loginTaskUser('create');
        $first = $this->createProjectFixture($ownerId, 'CRT', nextTaskNumber: 4, name: 'Create Alpha');
        $second = $this->createProjectFixture($ownerId, 'CRB', nextTaskNumber: 2, name: 'Create Beta');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();
        $qaStateId = $first['states']['QA']->getId();

        $created = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
            'title' => '  Full task  ',
            'description' => 'Created through the API',
            'priority' => 6,
            'projectIds' => [$firstProjectId, $secondProjectId],
            'dependencyIds' => [],
            'fieldValues' => [],
            'initialStates' => [$firstProjectId => $qaStateId],
        ]);
        self::assertSame(HttpStatus::CREATED, $created->getStatus());
        $detail = $this->decode($created);
        self::assertSame('Full task', $detail['title']);
        self::assertSame('Created through the API', $detail['description']);
        self::assertSame(6, $detail['priority']);
        self::assertSame(1, $detail['revision']);
        self::assertIsInt($detail['id']);
        self::assertArrayHasKey('created', $detail);
        self::assertArrayHasKey('updated', $detail);
        self::assertCount(2, $detail['projects']);
        self::assertSame([], $detail['fieldValues']);
        self::assertSame([], $detail['dependencies']);
        self::assertSame(0, $detail['hiddenDependencyCount']);
        self::assertSame([], $detail['availableFields']);
        self::assertSame('CRT-4', $detail['projects'][0]['projectIdValue']);
        self::assertSame('QA', $detail['projects'][0]['stateName']);
        self::assertSame('custom', $detail['projects'][0]['stateKind']);
        self::assertSame('CRB-2', $detail['projects'][1]['projectIdValue']);
        self::assertSame('TODO', $detail['projects'][1]['stateName']);

        $fetched = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $detail['id']);
        self::assertSame(HttpStatus::OK, $fetched->getStatus());
        self::assertSame($detail, $this->decode($fetched));

        foreach (['abc', '0', '-1', '1.2'] as $malformedId) {
            $response = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $malformedId);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $malformedId);
            self::assertNull($response->getContent());
        }
        $missing = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/999999');
        self::assertSame(HttpStatus::NOT_FOUND, $missing->getStatus());

        $invalidPriority = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $detail['id'],
            ['revision' => 1, 'priority' => 11],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $invalidPriority->getStatus());

        $missingRevision = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $detail['id'],
            ['title' => 'Missing revision'],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $missingRevision->getStatus());

        $invalidRevision = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $detail['id'],
            ['revision' => 0, 'title' => 'Invalid revision'],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $invalidRevision->getStatus());

        $missingProjects = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
            'title' => 'No project',
            'priority' => 5,
        ]);
        self::assertSame(HttpStatus::BAD_REQUEST, $missingProjects->getStatus());

        $invisibleProject = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
            'title' => 'Invisible project',
            'priority' => 5,
            'projectIds' => [$firstProjectId, 999999],
        ]);
        self::assertSame(HttpStatus::NOT_FOUND, $invisibleProject->getStatus());

        $wrongState = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
            'title' => 'Wrong state',
            'priority' => 5,
            'projectIds' => [$firstProjectId],
            'initialStates' => [$secondProjectId => $second['states']['TODO']->getId()],
        ]);
        self::assertSame(HttpStatus::BAD_REQUEST, $wrongState->getStatus());

        $updated = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $detail['id'],
            [
                'revision' => 1,
                'title' => 'Renamed task',
                'description' => 'Updated',
                'priority' => 9,
            ],
        );
        self::assertSame(HttpStatus::OK, $updated->getStatus());
        $updatedDetail = $this->decode($updated);
        self::assertSame('Renamed task', $updatedDetail['title']);
        self::assertSame('Updated', $updatedDetail['description']);
        self::assertSame(9, $updatedDetail['priority']);
        self::assertSame(2, $updatedDetail['revision']);

        $stale = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $detail['id'],
            ['revision' => 1, 'title' => 'Stale rename'],
        );
        self::assertSame(HttpStatus::CONFLICT, $stale->getStatus());
        self::assertNull($stale->getContent());
        $afterStale = $this->decode(
            $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $detail['id']),
        );
        self::assertSame('Renamed task', $afterStale['title']);
        self::assertSame(2, $afterStale['revision']);

        $toDelete = $this->createTaskViaApi('Delete me', [$firstProjectId]);
        $deleted = $this->simulateApiRequest(
            HttpMethod::DELETE,
            '/api/projects/tasks/' . $toDelete['id'],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertNull($deleted->getContent());
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $toDelete['id'])->getStatus(),
        );
    }

    public function testTaskIsHiddenFromUnrelatedUsersAndVisibleToAssignedMembers(): void
    {
        $ownerId = $this->loginTaskUser('hidden-owner');
        $fixture = $this->createProjectFixture($ownerId, 'HID');
        $projectId = $fixture['project']->getId();
        $task = $this->createTaskViaApi('Hidden task', [$projectId]);
        $taskId = $task['id'];

        $strangerId = $this->loginTaskUser('hidden-stranger');
        $strangerProject = $this->createProjectFixture($strangerId, 'STR');

        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $taskId)->getStatus(),
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/projects/tasks/' . $taskId,
                ['revision' => 1, 'title' => 'Stolen'],
            )->getStatus(),
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(HttpMethod::DELETE, '/api/projects/tasks/' . $taskId)->getStatus(),
        );
        self::assertSame(0, $this->searchTasks([])['total']);
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/tasks/' . $taskId . '/projects',
                ['projectId' => $strangerProject['project']->getId()],
            )->getStatus(),
        );

        $this->addProjectMemberFixture($projectId, $strangerId);
        $visible = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $taskId);
        self::assertSame(HttpStatus::OK, $visible->getStatus());
        self::assertSame(1, $this->searchTasks([])['total']);
    }

    public function testAddAndRemoveProjectRejectsDuplicateAndLastMembership(): void
    {
        $ownerId = $this->loginTaskUser('membership');
        $first = $this->createProjectFixture($ownerId, 'MEA', nextTaskNumber: 1);
        $second = $this->createProjectFixture($ownerId, 'MEB', nextTaskNumber: 5);
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();
        $task = $this->createTaskViaApi('Membership task', [$firstProjectId]);
        $taskId = $task['id'];

        $added = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $taskId . '/projects',
            ['projectId' => $secondProjectId],
        );
        self::assertSame(HttpStatus::OK, $added->getStatus());
        $withBoth = $this->decode($added);
        self::assertCount(2, $withBoth['projects']);
        self::assertSame('MEB-5', $withBoth['projects'][1]['projectIdValue']);

        $duplicate = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $taskId . '/projects',
            ['projectId' => $secondProjectId],
        );
        self::assertSame(HttpStatus::CONFLICT, $duplicate->getStatus());

        $removed = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $taskId . '/projects/remove',
            ['projectId' => $firstProjectId],
        );
        self::assertSame(HttpStatus::OK, $removed->getStatus());
        $remaining = $this->decode($removed);
        self::assertCount(1, $remaining['projects']);
        self::assertSame($secondProjectId, $remaining['projects'][0]['projectId']);

        $lastRemoval = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $taskId . '/projects/remove',
            ['projectId' => $secondProjectId],
        );
        self::assertSame(HttpStatus::CONFLICT, $lastRemoval->getStatus());
        self::assertNull($lastRemoval->getContent());
    }

    public function testStateTransitionsGateOnDoneDependenciesAndAllowBackwardsMoves(): void
    {
        $ownerId = $this->loginTaskUser('state');
        $first = $this->createProjectFixture($ownerId, 'STA');
        $second = $this->createProjectFixture($ownerId, 'STB');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();

        $blocker = $this->createTaskViaApi('Blocker', [$firstProjectId]);
        $blocked = $this->createTaskViaApi('Blocked', [$firstProjectId, $secondProjectId]);
        $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $blocked['id'] . '/dependencies',
            ['dependsOnTaskId' => $blocker['id']],
        );

        self::assertSame(
            HttpStatus::CONFLICT,
            $this->transitionState($firstProjectId, $blocked['id'], $first['states']['WIP']->getId())->getStatus(),
        );
        self::assertSame(
            HttpStatus::CONFLICT,
            $this->transitionState($secondProjectId, $blocked['id'], $second['states']['WIP']->getId())->getStatus(),
        );

        self::assertSame(
            HttpStatus::OK,
            $this->transitionState($firstProjectId, $blocker['id'], $first['states']['Done']->getId())->getStatus(),
        );
        self::assertSame(
            HttpStatus::CONFLICT,
            $this->transitionState($secondProjectId, $blocked['id'], $second['states']['WIP']->getId())->getStatus(),
        );
        $inWip = $this->transitionState($firstProjectId, $blocked['id'], $first['states']['WIP']->getId());
        self::assertSame(HttpStatus::OK, $inWip->getStatus());
        self::assertSame('WIP', $this->decode($inWip)['projects'][0]['stateName']);

        $backwards = $this->transitionState($firstProjectId, $blocked['id'], $first['states']['TODO']->getId());
        self::assertSame(HttpStatus::OK, $backwards->getStatus());
        self::assertSame('TODO', $this->decode($backwards)['projects'][0]['stateName']);

        $withUnmetDependency = $this->createTaskViaApi('Backwards with blocker', [$firstProjectId]);
        $unfinished = $this->createTaskViaApi('Unfinished blocker', [$firstProjectId]);
        self::assertSame(
            HttpStatus::OK,
            $this->transitionState(
                $firstProjectId,
                $withUnmetDependency['id'],
                $first['states']['WIP']->getId(),
            )->getStatus(),
        );
        $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $withUnmetDependency['id'] . '/dependencies',
            ['dependsOnTaskId' => $unfinished['id']],
        );
        $backwardsWithUnmetDependency = $this->transitionState(
            $firstProjectId,
            $withUnmetDependency['id'],
            $first['states']['TODO']->getId(),
        );
        self::assertSame(HttpStatus::OK, $backwardsWithUnmetDependency->getStatus());

        $foreignState = $this->transitionState(
            $firstProjectId,
            $blocked['id'],
            $second['states']['TODO']->getId(),
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $foreignState->getStatus());
    }

    public function testDependencyGateAppliesToWipPlusMovesAndWipPlusCreation(): void
    {
        $ownerId = $this->loginTaskUser('wip-gate');
        $fixture = $this->createProjectFixture($ownerId, 'WPG');
        $projectId = $fixture['project']->getId();
        $blocker = $this->createTaskViaApi('Blocker', [$projectId]);

        $inWip = $this->createTaskViaApi('In WIP', [$projectId], [
            'initialStates' => [$projectId => $fixture['states']['WIP']->getId()],
        ]);
        $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $inWip['id'] . '/dependencies',
            ['dependsOnTaskId' => $blocker['id']],
        );
        $doneConflict = $this->transitionState($projectId, $inWip['id'], $fixture['states']['Done']->getId());
        self::assertSame(HttpStatus::CONFLICT, $doneConflict->getStatus());
        self::assertNull($doneConflict->getContent());

        $done = $this->createTaskViaApi('Done task', [$projectId], [
            'initialStates' => [$projectId => $fixture['states']['Done']->getId()],
        ]);
        $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $done['id'] . '/dependencies',
            ['dependsOnTaskId' => $blocker['id']],
        );
        self::assertSame(
            HttpStatus::CONFLICT,
            $this->transitionState($projectId, $done['id'], $fixture['states']['WIP']->getId())->getStatus(),
        );

        foreach (['WIP', 'Done'] as $stateName) {
            $response = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
                'title' => 'Blocked create',
                'priority' => 5,
                'projectIds' => [$projectId],
                'dependencyIds' => [$blocker['id']],
                'initialStates' => [$projectId => $fixture['states'][$stateName]->getId()],
            ]);
            self::assertSame(HttpStatus::CONFLICT, $response->getStatus(), $stateName);
            self::assertNull($response->getContent(), $stateName);
        }
        self::assertSame(3, $this->searchTasks([])['total']);
    }

    public function testDependencyConflictsAreRejected(): void
    {
        $ownerId = $this->loginTaskUser('dependency');
        $fixture = $this->createProjectFixture($ownerId, 'DCN');
        $projectId = $fixture['project']->getId();
        $first = $this->createTaskViaApi('First', [$projectId]);
        $second = $this->createTaskViaApi('Second', [$projectId]);
        $third = $this->createTaskViaApi('Third', [$projectId]);

        $added = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $first['id'] . '/dependencies',
            ['dependsOnTaskId' => $second['id']],
        );
        self::assertSame(HttpStatus::OK, $added->getStatus());
        self::assertSame($second['id'], $this->decode($added)['dependencies'][0]['id']);
        self::assertSame([], $this->decode($added)['dependents']);
        $blocker = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . $second['id'],
        );
        self::assertSame(HttpStatus::OK, $blocker->getStatus());
        self::assertSame($first['id'], $this->decode($blocker)['dependents'][0]['id']);
        self::assertSame('First', $this->decode($blocker)['dependents'][0]['title']);
        $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $second['id'] . '/dependencies',
            ['dependsOnTaskId' => $third['id']],
        );

        foreach ([
            [$third['id'], $first['id']],
            [$first['id'], $second['id']],
            [$first['id'], $first['id']],
        ] as [$taskId, $dependencyId]) {
            $conflict = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/tasks/' . $taskId . '/dependencies',
                ['dependsOnTaskId' => $dependencyId],
            );
            self::assertSame(HttpStatus::CONFLICT, $conflict->getStatus());
            self::assertNull($conflict->getContent());
        }

        $removed = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $first['id'] . '/dependencies/remove',
            ['dependsOnTaskId' => $second['id']],
        );
        self::assertSame(HttpStatus::OK, $removed->getStatus());
        self::assertSame([], $this->decode($removed)['dependencies']);
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/tasks/' . $first['id'] . '/dependencies/remove',
                ['dependsOnTaskId' => $second['id']],
            )->getStatus(),
        );
    }

    public function testDependencyRemovalRequiresTargetVisibility(): void
    {
        $ownerLogin = 'dependency-visibility-owner-' . bin2hex(random_bytes(4));
        $memberLogin = 'dependency-visibility-member-' . bin2hex(random_bytes(4));
        $this->loginUser($ownerLogin, 'Dependency Owner');
        $owner = $this->sessionService->getUserData();
        self::assertNotNull($owner);
        $ownerId = IdTestUtils::requireId($owner->id);

        $visible = $this->createProjectFixture($ownerId, 'DVA', name: 'Visible dependency project');
        $hidden = $this->createProjectFixture($ownerId, 'DVH', name: 'Hidden dependency project');
        $visibleProjectId = IdTestUtils::requireId($visible['project']->getId());
        $hiddenProjectId = IdTestUtils::requireId($hidden['project']->getId());

        $this->loginUser($memberLogin, 'Dependency Member');
        $member = $this->sessionService->getUserData();
        self::assertNotNull($member);
        $memberId = IdTestUtils::requireId($member->id);
        $this->addProjectMemberFixture($visibleProjectId, $memberId);

        $this->loginUser($ownerLogin, 'Dependency Owner');
        $source = $this->createTaskViaApi('Visible source', [$visibleProjectId]);
        $hiddenBlocker = $this->createTaskViaApi('Hidden blocker secret', [$hiddenProjectId], [
            'description' => 'Hidden description secret',
        ]);
        $sharedBlocker = $this->createTaskViaApi('Shared blocker', [$visibleProjectId, $hiddenProjectId], [
            'initialStates' => [
                $visibleProjectId => IdTestUtils::requireId($visible['states']['WIP']->getId()),
                $hiddenProjectId => IdTestUtils::requireId($hidden['states']['Rejected']->getId()),
            ],
        ]);
        $sourceId = IdTestUtils::requireId($source['id']);
        $hiddenBlockerId = IdTestUtils::requireId($hiddenBlocker['id']);
        $sharedBlockerId = IdTestUtils::requireId($sharedBlocker['id']);

        foreach ([$hiddenBlockerId, $sharedBlockerId] as $dependencyId) {
            $added = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/tasks/' . $sourceId . '/dependencies',
                ['dependsOnTaskId' => $dependencyId],
            );
            self::assertSame(HttpStatus::OK, $added->getStatus());
        }
        self::assertNotNull($this->taskDependencyEntityService->findOne($sourceId, $hiddenBlockerId));
        self::assertNotNull($this->taskDependencyEntityService->findOne($sourceId, $sharedBlockerId));

        $ownerBefore = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $sourceId);
        self::assertSame(HttpStatus::OK, $ownerBefore->getStatus());
        $ownerBeforeBody = $this->decode($ownerBefore);
        self::assertSame(
            [$hiddenBlockerId, $sharedBlockerId],
            array_column($ownerBeforeBody['dependencies'], 'id'),
        );
        self::assertSame(0, $ownerBeforeBody['hiddenDependencyCount']);
        $ownerDependencies = array_column($ownerBeforeBody['dependencies'], null, 'id');
        $ownerSharedMemberships = array_column(
            $ownerDependencies[$sharedBlockerId]['projects'],
            null,
            'projectId',
        );
        self::assertCount(2, $ownerSharedMemberships);
        $ownerVisibleMembership = $ownerSharedMemberships[$visibleProjectId];
        $ownerHiddenMembership = $ownerSharedMemberships[$hiddenProjectId];
        self::assertSame('WIP', $ownerVisibleMembership['stateName']);
        self::assertSame('Rejected', $ownerHiddenMembership['stateName']);
        self::assertNotSame($ownerVisibleMembership['stateId'], $ownerHiddenMembership['stateId']);
        $hiddenBlockerProject = $ownerDependencies[$hiddenBlockerId]['projects'][0];

        $this->loginUser($memberLogin, 'Dependency Member');
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $hiddenBlockerId)->getStatus(),
        );
        self::assertSame(
            HttpStatus::OK,
            $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $sharedBlockerId)->getStatus(),
        );
        $memberBefore = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $sourceId);
        self::assertSame(HttpStatus::OK, $memberBefore->getStatus());
        $memberBeforeBody = $this->decode($memberBefore);
        self::assertSame([$sharedBlockerId], array_column($memberBeforeBody['dependencies'], 'id'));
        self::assertSame(1, $memberBeforeBody['hiddenDependencyCount']);
        self::assertStringNotContainsString('Hidden blocker secret', (string)$memberBefore->getContent());
        self::assertStringNotContainsString('Hidden description secret', (string)$memberBefore->getContent());
        self::assertStringNotContainsString($hidden['project']->getName(), (string)$memberBefore->getContent());
        self::assertStringNotContainsString($hidden['project']->getSlug(), (string)$memberBefore->getContent());
        self::assertStringNotContainsString(
            $hiddenBlockerProject['projectIdValue'],
            (string)$memberBefore->getContent(),
        );

        $memberSharedBlocker = $memberBeforeBody['dependencies'][0];
        self::assertSame($sharedBlockerId, $memberSharedBlocker['id']);
        self::assertCount(1, $memberSharedBlocker['projects']);
        $memberVisibleMembership = $memberSharedBlocker['projects'][0];
        self::assertSame($visibleProjectId, $memberVisibleMembership['projectId']);
        self::assertSame($ownerVisibleMembership['projectIdValue'], $memberVisibleMembership['projectIdValue']);
        self::assertSame($ownerVisibleMembership['stateId'], $memberVisibleMembership['stateId']);
        self::assertSame('WIP', $memberVisibleMembership['stateName']);
        self::assertSame('wip', $memberVisibleMembership['stateKind']);
        $encodedMemberSharedBlocker = json_encode($memberSharedBlocker, JSON_THROW_ON_ERROR);
        foreach ([
            $ownerHiddenMembership['projectName'],
            $ownerHiddenMembership['slug'],
            $ownerHiddenMembership['projectIdValue'],
            $ownerHiddenMembership['stateName'],
            $ownerHiddenMembership['stateKind'],
            '"projectId":' . $hiddenProjectId,
            '"stateId":' . $ownerHiddenMembership['stateId'],
        ] as $hiddenValue) {
            self::assertStringNotContainsString($hiddenValue, $encodedMemberSharedBlocker);
        }

        $wipStateId = IdTestUtils::requireId($visible['states']['WIP']->getId());
        self::assertSame(
            HttpStatus::CONFLICT,
            $this->transitionState($visibleProjectId, $sourceId, $wipStateId)->getStatus(),
        );

        $hiddenRemoval = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $sourceId . '/dependencies/remove',
            ['dependsOnTaskId' => $hiddenBlockerId],
        );
        self::assertSame(HttpStatus::NOT_FOUND, $hiddenRemoval->getStatus());
        self::assertNull($hiddenRemoval->getContent());
        self::assertNotNull($this->taskDependencyEntityService->findOne($sourceId, $hiddenBlockerId));
        self::assertNotNull($this->taskDependencyEntityService->findOne($sourceId, $sharedBlockerId));
        self::assertCount(2, $this->taskDependencyEntityService->findForTask($sourceId));
        self::assertSame(
            HttpStatus::CONFLICT,
            $this->transitionState($visibleProjectId, $sourceId, $wipStateId)->getStatus(),
        );

        $this->loginUser($ownerLogin, 'Dependency Owner');
        $ownerRemoval = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $sourceId . '/dependencies/remove',
            ['dependsOnTaskId' => $hiddenBlockerId],
        );
        self::assertSame(HttpStatus::OK, $ownerRemoval->getStatus());
        self::assertNull($this->taskDependencyEntityService->findOne($sourceId, $hiddenBlockerId));
        self::assertNotNull($this->taskDependencyEntityService->findOne($sourceId, $sharedBlockerId));
        $ownerAfter = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $sourceId);
        self::assertSame(HttpStatus::OK, $ownerAfter->getStatus());
        self::assertSame([$sharedBlockerId], array_column($this->decode($ownerAfter)['dependencies'], 'id'));
        self::assertSame(0, $this->decode($ownerAfter)['hiddenDependencyCount']);

        $this->loginUser($memberLogin, 'Dependency Member');
        $sharedRemoval = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $sourceId . '/dependencies/remove',
            ['dependsOnTaskId' => $sharedBlockerId],
        );
        self::assertSame(HttpStatus::OK, $sharedRemoval->getStatus());
        self::assertNull($this->taskDependencyEntityService->findOne($sourceId, $sharedBlockerId));
        self::assertSame([], $this->taskDependencyEntityService->findForTask($sourceId));
        $memberAfter = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $sourceId);
        self::assertSame(HttpStatus::OK, $memberAfter->getStatus());
        self::assertSame([], $this->decode($memberAfter)['dependencies']);
        self::assertSame(0, $this->decode($memberAfter)['hiddenDependencyCount']);
    }

    public function testInverseBlocksAddRemoveAuthorizationUsesTheSelectedTaskEndpoint(): void
    {
        $ownerLogin = 'inverse-blocks-owner-' . bin2hex(random_bytes(4));
        $memberLogin = 'inverse-blocks-member-' . bin2hex(random_bytes(4));
        $this->loginUser($ownerLogin, 'Inverse Blocks Owner');
        $owner = $this->sessionService->getUserData();
        self::assertNotNull($owner);
        $ownerId = IdTestUtils::requireId($owner->id);
        $visible = $this->createProjectFixture($ownerId, 'IVB', name: 'Visible inverse project');
        $hidden = $this->createProjectFixture($ownerId, 'IVH', name: 'Hidden inverse project');
        $visibleProjectId = IdTestUtils::requireId($visible['project']->getId());
        $hiddenProjectId = IdTestUtils::requireId($hidden['project']->getId());

        $this->loginUser($memberLogin, 'Inverse Blocks Member');
        $member = $this->sessionService->getUserData();
        self::assertNotNull($member);
        $memberId = IdTestUtils::requireId($member->id);
        $this->addProjectMemberFixture($visibleProjectId, $memberId);

        $this->loginUser($ownerLogin, 'Inverse Blocks Owner');
        $current = $this->createTaskViaApi('Current visible task', [$visibleProjectId]);
        $selected = $this->createTaskViaApi('Selected hidden task', [$hiddenProjectId]);
        $currentId = IdTestUtils::requireId($current['id']);
        $selectedId = IdTestUtils::requireId($selected['id']);
        $selectedPath = '/api/projects/tasks/' . $selectedId . '/dependencies';

        // Blocks is the inverse use of the existing endpoint: the selected
        // task is the path task and the panel's current task is dependsOnTaskId.
        $added = $this->simulateApiRequest(
            HttpMethod::POST,
            $selectedPath,
            ['dependsOnTaskId' => $currentId],
        );
        self::assertSame(HttpStatus::OK, $added->getStatus());
        $addedBody = $this->decode($added);
        self::assertSame($selectedId, $addedBody['id']);
        self::assertSame([$currentId], array_column($addedBody['dependencies'], 'id'));
        self::assertNotNull($this->taskDependencyEntityService->findOne($selectedId, $currentId));

        $this->loginUser($memberLogin, 'Inverse Blocks Member');
        self::assertSame(
            HttpStatus::OK,
            $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $currentId)->getStatus(),
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $selectedId)->getStatus(),
        );
        foreach ([$selectedPath, $selectedPath . '/remove'] as $path) {
            $denied = $this->simulateApiRequest(
                HttpMethod::POST,
                $path,
                ['dependsOnTaskId' => $currentId],
            );
            self::assertSame(HttpStatus::NOT_FOUND, $denied->getStatus(), $path);
            self::assertNull($denied->getContent(), $path);
            self::assertNotNull(
                $this->taskDependencyEntityService->findOne($selectedId, $currentId),
                'An invisible selected task must not be mutated through the inverse direction.',
            );
        }

        $this->loginUser($ownerLogin, 'Inverse Blocks Owner');
        $removed = $this->simulateApiRequest(
            HttpMethod::POST,
            $selectedPath . '/remove',
            ['dependsOnTaskId' => $currentId],
        );
        self::assertSame(HttpStatus::OK, $removed->getStatus());
        self::assertSame([], $this->decode($removed)['dependencies']);
        self::assertNull($this->taskDependencyEntityService->findOne($selectedId, $currentId));
    }

    public function testInverseBlocksAddRemoveAllowsAMemberWhoCanSeeBothTasks(): void
    {
        $ownerLogin = 'inverse-allowed-owner-' . bin2hex(random_bytes(4));
        $memberLogin = 'inverse-allowed-member-' . bin2hex(random_bytes(4));
        $this->loginUser($ownerLogin, 'Inverse Allowed Owner');
        $owner = $this->sessionService->getUserData();
        self::assertNotNull($owner);
        $ownerId = IdTestUtils::requireId($owner->id);
        $fixture = $this->createProjectFixture($ownerId, 'IVA');
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $this->loginUser($memberLogin, 'Inverse Allowed Member');
        $member = $this->sessionService->getUserData();
        self::assertNotNull($member);
        $memberId = IdTestUtils::requireId($member->id);
        $this->addProjectMemberFixture($projectId, $memberId);

        $this->loginUser($ownerLogin, 'Inverse Allowed Owner');
        $current = $this->createTaskViaApi('Current shared task', [$projectId]);
        $selected = $this->createTaskViaApi('Selected shared task', [$projectId]);
        $currentId = IdTestUtils::requireId($current['id']);
        $selectedId = IdTestUtils::requireId($selected['id']);

        $this->loginUser($memberLogin, 'Inverse Allowed Member');
        $path = '/api/projects/tasks/' . $selectedId . '/dependencies';
        $added = $this->simulateApiRequest(
            HttpMethod::POST,
            $path,
            ['dependsOnTaskId' => $currentId],
        );
        self::assertSame(HttpStatus::OK, $added->getStatus());
        self::assertSame([$currentId], array_column($this->decode($added)['dependencies'], 'id'));

        $removed = $this->simulateApiRequest(
            HttpMethod::POST,
            $path . '/remove',
            ['dependsOnTaskId' => $currentId],
        );
        self::assertSame(HttpStatus::OK, $removed->getStatus());
        self::assertSame([], $this->decode($removed)['dependencies']);
        self::assertNull($this->taskDependencyEntityService->findOne($selectedId, $currentId));
    }

    public function testDynamicFieldsAreInheritedValidatedAndRetainedAfterProjectRemoval(): void
    {
        $ownerId = $this->loginTaskUser('fields');
        $first = $this->createProjectFixture($ownerId, 'FLA');
        $second = $this->createProjectFixture($ownerId, 'FLB');
        $third = $this->createProjectFixture($ownerId, 'FLC');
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
            required: true,
            position: 4,
        );
        $secondText = $this->createTaskFieldFixture($secondProjectId, 'Customer', ProjectFieldType::TEXT);
        $thirdText = $this->createTaskFieldFixture($thirdProjectId, 'Hidden', ProjectFieldType::TEXT);

        $task = $this->createTaskViaApi('Dynamic task', [$firstProjectId, $secondProjectId], [
            'fieldValues' => [
                $text->getId() => 'Hello',
                $number->getId() => 42,
                $date->getId() => '2026-12-06',
                $select->getId() => 'High',
                $checkbox->getId() => true,
                $secondText->getId() => 'Acme',
            ],
        ]);
        self::assertSame('Hello', $task['fieldValues'][$text->getId()]);
        self::assertSame('42', $task['fieldValues'][$number->getId()]);
        self::assertSame('1', $task['fieldValues'][$checkbox->getId()]);
        self::assertSame('Acme', $task['fieldValues'][$secondText->getId()]);
        self::assertCount(6, $task['availableFields']);
        $approved = $this->findField($task['availableFields'], $checkbox->getId());
        self::assertTrue($approved['required']);
        $severity = $this->findField($task['availableFields'], $select->getId());
        self::assertSame(['Low', 'High'], $severity['options']);

        foreach ([
            [$number->getId() => 'abc'],
            [$date->getId() => '2026-02-30'],
            [$select->getId() => 'Critical'],
            [$checkbox->getId() => 2],
            [$text->getId() => str_repeat('x', 1001)],
            [$thirdText->getId() => 'Not inherited'],
        ] as $invalidFieldValues) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/projects/tasks/' . $task['id'],
                ['revision' => 1, 'fieldValues' => $invalidFieldValues],
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus());
            self::assertNull($invalid->getContent());
        }

        $removed = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $task['id'] . '/projects/remove',
            ['projectId' => $firstProjectId],
        );
        self::assertSame(HttpStatus::OK, $removed->getStatus());
        $remaining = $this->decode($removed);
        self::assertSame([$secondText->getId() => 'Acme'], $remaining['fieldValues']);
        self::assertCount(1, $remaining['availableFields']);
        self::assertSame($secondText->getId(), $remaining['availableFields'][0]['id']);
        self::assertArrayNotHasKey($checkbox->getId(), array_column($remaining['availableFields'], 'id', 'id'));
    }

    public function testDuplicateNormalizedFieldKeysUseLastValueOverApi(): void
    {
        $ownerId = $this->loginTaskUser('field-keys');
        $fixture = $this->createProjectFixture($ownerId, 'FKY');
        $projectId = $fixture['project']->getId();
        $text = $this->createTaskFieldFixture($projectId, 'Summary', ProjectFieldType::TEXT);
        $fieldId = IdTestUtils::requireId($text->getId());
        $leadingZeroKey = '0' . $fieldId;

        $task = $this->createTaskViaApi('Duplicate key task', [$projectId], [
            'fieldValues' => [
                $fieldId => 'first',
                $leadingZeroKey => 'last',
            ],
        ]);
        self::assertSame([$fieldId => 'last'], $task['fieldValues']);

        $invalid = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $task['id'],
            [
                'revision' => 1,
                'fieldValues' => [
                    $leadingZeroKey => 'kept',
                    'not-a-field' => 'invalid',
                ],
            ],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus());
        self::assertNull($invalid->getContent());

        $updated = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $task['id'],
            [
                'revision' => 1,
                'fieldValues' => [
                    $fieldId => null,
                    $leadingZeroKey => 'restored',
                ],
            ],
        );
        self::assertSame(HttpStatus::OK, $updated->getStatus());
        self::assertSame([$fieldId => 'restored'], $this->decode($updated)['fieldValues']);

        $cleared = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $task['id'],
            [
                'revision' => 2,
                'fieldValues' => [
                    $leadingZeroKey => 'ignored',
                    $fieldId => null,
                ],
            ],
        );
        self::assertSame(HttpStatus::OK, $cleared->getStatus());
        self::assertSame([], $this->decode($cleared)['fieldValues']);
    }

    public function testSearchFiltersPaginationAndShape(): void
    {
        $ownerId = $this->loginTaskUser('search');
        $first = $this->createProjectFixture($ownerId, 'SRA');
        $second = $this->createProjectFixture($ownerId, 'SRB');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();

        $firstTask = $this->createTaskViaApi('Fix login bug', [$firstProjectId], ['priority' => 2]);
        $secondTask = $this->createTaskViaApi('Fix logout bug', [$firstProjectId], ['priority' => 8]);
        $thirdTask = $this->createTaskViaApi('Write docs', [$secondProjectId], [
            'priority' => 5,
            'initialStates' => [$secondProjectId => $second['states']['QA']->getId()],
        ]);
        $this->createTaskViaApi('Other work', [$secondProjectId], ['priority' => 1]);
        $this->transitionStateBetween(HttpMethod::POST, $firstProjectId, $firstTask['id'], $first['states']['WIP']->getId());

        $createdField = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $firstProjectId . '/fields',
            ['name' => 'Summary', 'fieldType' => 'text'],
        ));
        $summaryFieldId = $createdField['fields'][0]['id'];

        $byTitle = $this->searchTasks(['q' => 'login']);
        self::assertSame([$firstTask['id']], array_column($byTitle['tasks'], 'id'));
        self::assertSame(1, $byTitle['total']);
        self::assertSame(1, $byTitle['page']);
        self::assertSame(25, $byTitle['perPage']);
        self::assertSame(
            ['id', 'title', 'description', 'priority', 'revision', 'created', 'updated', 'projects', 'fieldValues'],
            array_keys($byTitle['tasks'][0]),
        );

        $byProject = $this->searchTasks(['projectId' => (string)$firstProjectId]);
        self::assertSame(2, $byProject['total']);
        self::assertSame([$secondTask['id'], $firstTask['id']], array_column($byProject['tasks'], 'id'));

        $byProjectIdValue = $this->searchTasks([
            'projectIdValue' => $firstTask['projects'][0]['projectIdValue'],
        ]);
        self::assertSame([$firstTask['id']], array_column($byProjectIdValue['tasks'], 'id'));

        $byStateId = $this->searchTasks([
            'stateId' => (string)$first['states']['WIP']->getId(),
            'projectId' => (string)$firstProjectId,
        ]);
        self::assertSame([$firstTask['id']], array_column($byStateId['tasks'], 'id'));

        $byState = $this->searchTasks(['state' => 'qa']);
        self::assertSame([$thirdTask['id']], array_column($byState['tasks'], 'id'));

        $byPriority = $this->searchTasks(['priorityMin' => '5', 'priorityMax' => '8']);
        self::assertSame(2, $byPriority['total']);
        self::assertSame([$thirdTask['id'], $secondTask['id']], array_column($byPriority['tasks'], 'id'));

        $today = (new DateTime())->format('Y-m-d');
        self::assertSame(4, $this->searchTasks(['createdFrom' => $today, 'createdTo' => $today])['total']);
        self::assertSame(0, $this->searchTasks(['createdFrom' => '2999-01-01'])['total']);
        self::assertSame(0, $this->searchTasks(['createdTo' => '2000-01-01'])['total']);

        $pageTwo = $this->searchTasks(['page' => '2', 'perPage' => '2']);
        self::assertSame(2, $pageTwo['page']);
        self::assertSame(2, $pageTwo['perPage']);
        self::assertSame(4, $pageTwo['total']);
        self::assertCount(2, $pageTwo['tasks']);

        $fieldTask = $this->createTaskViaApi('Field target', [$firstProjectId], [
            'fieldValues' => [$summaryFieldId => 'Needle value'],
        ]);
        $byField = $this->searchTasks([
            'projectId' => (string)$firstProjectId,
            'fieldValues' => [$summaryFieldId => 'needle'],
        ]);
        self::assertSame([$fieldTask['id']], array_column($byField['tasks'], 'id'));
        self::assertSame(1, $byField['total']);
        self::assertSame(
            0,
            $this->searchTasks([
                'projectId' => (string)$firstProjectId,
                'fieldValues' => [$summaryFieldId => 'missing'],
            ])['total'],
        );

        foreach ([
            ['projectId' => 'abc'],
            ['perPage' => '101'],
            ['priorityMin' => '0'],
            ['createdFrom' => '2026-13-01'],
            ['fieldValues' => [$summaryFieldId => 'needle']],
            ['projectId' => (string)$firstProjectId, 'fieldValues' => [999_999 => 'needle']],
            ['projectId' => (string)$firstProjectId, 'fieldValues' => [$summaryFieldId => ['nested']]],
        ] as $invalidQuery) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/search',
                $invalidQuery,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), json_encode($invalidQuery));
        }

        $strangerId = $this->loginTaskUser('search-stranger');
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/search',
                ['projectId' => (string)$firstProjectId],
            )->getStatus(),
        );
        self::assertSame(0, $this->searchTasks([])['total']);
    }

    public function testApiKeyAuthenticationWorksWithoutASession(): void
    {
        $ownerId = $this->loginTaskUser('api-key');
        $fixture = $this->createProjectFixture($ownerId, 'KEY');
        $projectId = $fixture['project']->getId();
        $apiKey = $this->apiKeyService->generateForUser($ownerId);
        $this->sessionService->destroySession();
        $headers = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey];

        $created = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks',
            [
                'title' => 'API key task',
                'priority' => 5,
                'projectIds' => [$projectId],
            ],
            $headers,
        );
        self::assertSame(HttpStatus::CREATED, $created->getStatus());
        $task = $this->decode($created);

        $fetched = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . $task['id'],
            headers: $headers,
        );
        self::assertSame(HttpStatus::OK, $fetched->getStatus());
        self::assertSame('API key task', $this->decode($fetched)['title']);

        $comment = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $task['id'] . '/comments',
            ['body' => 'API key decision', 'decision' => ['type' => 'simple']],
            $headers,
        );
        self::assertSame(HttpStatus::CREATED, $comment->getStatus());
        $commentData = $this->decode($comment);
        $resolved = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $task['id'] . '/comments/' . $commentData['id'] . '/decision',
            ['optionId' => $commentData['decision']['options'][0]['id']],
            $headers,
        );
        self::assertSame(HttpStatus::OK, $resolved->getStatus());
        self::assertSame('decided', $this->decode($resolved)['decision']['status']);

        $searched = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/search',
            [],
            $headers,
        );
        self::assertSame(HttpStatus::OK, $searched->getStatus());
        self::assertSame(1, $this->decode($searched)['total']);
    }

    public function testApiKeyTaskRequestUsesRequestIdentityWithoutWritingSessionOrEmittingCookie(): void
    {
        $ownerId = $this->loginTaskUser('api-key-isolation');
        $fixture = $this->createProjectFixture($ownerId, 'ISO');
        $projectId = $fixture['project']->getId();
        $apiKey = $this->apiKeyService->generateForUser($ownerId);
        $this->sessionService->destroySession();
        self::assertSame(PHP_SESSION_NONE, session_status());

        $sentinelSessionId = 'sentinel-' . bin2hex(random_bytes(8));
        $sentinelCreated = new DateTime('2026-01-02 03:04:05');
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $sentinelSessionId,
            created: $sentinelCreated,
            data: 'sentinel-data',
        ));
        $sessionBefore = $_SESSION;
        $headers = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey];

        $cookieEmitterProperty = new ReflectionProperty(SessionService::class, 'cookieEmitter');
        $previousCookieEmitter = $cookieEmitterProperty->getValue($this->sessionService);
        $emittedCookies = [];
        $this->sessionService->setCookieEmitter(
            static function (string $name, string $value, array $options) use (&$emittedCookies): void {
                $emittedCookies[] = ['name' => $name, 'value' => $value, 'options' => $options];
            },
        );
        try {
            $created = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/tasks',
                [
                    'title' => 'Isolated API task',
                    'priority' => 5,
                    'projectIds' => [$projectId],
                ],
                $headers,
            );
            $suggested = $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/suggest',
                ['q' => 'Isolated'],
                $headers,
            );
        } finally {
            $cookieEmitterProperty->setValue($this->sessionService, $previousCookieEmitter);
        }

        self::assertSame(HttpStatus::CREATED, $created->getStatus());
        self::assertSame(HttpStatus::OK, $suggested->getStatus());
        self::assertSame('Isolated API task', $this->decode($suggested)['tasks'][0]['title']);
        self::assertSame([], $emittedCookies, 'API key authentication must not emit a session cookie.');
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertArrayNotHasKey(SessionService::SESSION_NAME, $_COOKIE);
        self::assertSame($sessionBefore, $_SESSION, 'API key authentication must not write session data.');
        self::assertSame($ownerId, $this->requestIdentityService->getUserId());
        self::assertTrue($this->requestIdentityService->isAuthenticatedViaApi());
        $sentinelSession = $this->sessionEntityService->findOneBySessionId($sentinelSessionId);
        self::assertNotNull($sentinelSession);
        self::assertSame('sentinel-data', $sentinelSession->getData());
        self::assertSame(
            $sentinelCreated->format('Y-m-d H:i:s'),
            $sentinelSession->getCreated()?->format('Y-m-d H:i:s'),
            'API key authentication must not update a session row.',
        );

        $anonymous = $this->simulateApiRequest(HttpMethod::GET, '/api/projects');
        self::assertSame(HttpStatus::UNAUTHORIZED, $anonymous->getStatus());
        self::assertNull($this->requestIdentityService->getUserData());

        $this->loginUser('api-key-session-parity-' . bin2hex(random_bytes(4)), 'Session Parity User');
        $sessionUserId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($sessionUserId);
        $sessionResponse = $this->simulateApiRequest(HttpMethod::GET, '/api/projects');
        self::assertSame(HttpStatus::OK, $sessionResponse->getStatus());
        self::assertSame($sessionUserId, $this->requestIdentityService->getUserId());
        self::assertFalse($this->requestIdentityService->isAuthenticatedViaApi());
    }

    public function testTaskCommentsSupportCrudAndAuthorPermissions(): void
    {
        $ownerId = $this->loginTaskUser('comment-owner');
        $fixture = $this->createProjectFixture($ownerId, 'COM');
        $projectId = $fixture['project']->getId();
        $task = $this->createTaskViaApi('Commented task', [$projectId]);
        $taskId = $task['id'];
        $commentsPath = '/api/projects/tasks/' . $taskId . '/comments';

        $empty = $this->simulateApiRequest(HttpMethod::GET, $commentsPath);
        self::assertSame(HttpStatus::OK, $empty->getStatus());
        self::assertSame(['comments' => []], $this->decode($empty));

        $invalid = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, ['body' => '   ']);
        self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus());
        $tooLong = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, [
            'body' => str_repeat('x', TaskCommentService::MAX_BODY_LENGTH + 1),
        ]);
        self::assertSame(HttpStatus::BAD_REQUEST, $tooLong->getStatus());
        $missingBody = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, []);
        self::assertSame(HttpStatus::BAD_REQUEST, $missingBody->getStatus());

        $created = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, [
            'body' => '  First comment  ',
        ]);
        self::assertSame(HttpStatus::CREATED, $created->getStatus());
        $comment = $this->decode($created);
        self::assertSame($taskId, $comment['taskId']);
        self::assertSame($ownerId, $comment['authorId']);
        self::assertSame('First comment', $comment['body']);
        self::assertTrue($comment['canEdit']);
        self::assertTrue($comment['canDelete']);
        self::assertFalse($comment['edited']);
        $commentId = $comment['id'];

        $listed = $this->decode($this->simulateApiRequest(HttpMethod::GET, $commentsPath));
        self::assertCount(1, $listed['comments']);
        self::assertSame($commentId, $listed['comments'][0]['id']);

        $updated = $this->simulateApiRequest(
            HttpMethod::PATCH,
            $commentsPath . '/' . $commentId,
            ['body' => 'Updated comment'],
        );
        self::assertSame(HttpStatus::OK, $updated->getStatus());
        $updatedComment = $this->decode($updated);
        self::assertSame('Updated comment', $updatedComment['body']);
        $reloadedComments = $this->decode($this->simulateApiRequest(HttpMethod::GET, $commentsPath));
        self::assertSame($updatedComment, $reloadedComments['comments'][0]);

        $deleted = $this->simulateApiRequest(
            HttpMethod::DELETE,
            $commentsPath . '/' . $commentId,
        );
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertNull($deleted->getContent());
        self::assertSame(
            [],
            $this->decode($this->simulateApiRequest(HttpMethod::GET, $commentsPath))['comments'],
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::DELETE,
                $commentsPath . '/' . $commentId,
            )->getStatus(),
        );

        $shared = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            ['body' => 'Shared comment'],
        ));
        $sharedId = $shared['id'];

        $memberId = $this->loginTaskUser('comment-member');
        $this->addProjectMemberFixture($projectId, $memberId);
        $memberView = $this->decode($this->simulateApiRequest(HttpMethod::GET, $commentsPath));
        self::assertFalse($memberView['comments'][0]['canEdit']);
        self::assertFalse($memberView['comments'][0]['canDelete']);
        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateApiRequest(
                HttpMethod::PATCH,
                $commentsPath . '/' . $sharedId,
                ['body' => 'Hijacked'],
            )->getStatus(),
        );
        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateApiRequest(
                HttpMethod::DELETE,
                $commentsPath . '/' . $sharedId,
            )->getStatus(),
        );

        $this->loginTaskUser('comment-stranger');
        foreach ([
            [HttpMethod::GET, $commentsPath, null],
            [HttpMethod::POST, $commentsPath, ['body' => 'Nope']],
            [HttpMethod::PATCH, $commentsPath . '/' . $sharedId, ['body' => 'Nope']],
            [HttpMethod::DELETE, $commentsPath . '/' . $sharedId, null],
        ] as [$method, $path, $params]) {
            $response = $this->simulateApiRequest($method, $path, $params ?? []);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $path);
            self::assertNull($response->getContent(), $path);
        }

        foreach (['abc', '0', '-1'] as $malformedId) {
            self::assertSame(
                HttpStatus::NOT_FOUND,
                $this->simulateApiRequest(
                    HttpMethod::GET,
                    '/api/projects/tasks/' . $malformedId . '/comments',
                )->getStatus(),
            );
            self::assertSame(
                HttpStatus::NOT_FOUND,
                $this->simulateApiRequest(
                    HttpMethod::PATCH,
                    $commentsPath . '/' . $malformedId,
                    ['body' => 'Nope'],
                )->getStatus(),
            );
        }
    }

    public function testDecisionCommentsSupportCreationResolutionAndConflicts(): void
    {
        $ownerId = $this->loginTaskUser('decision-http-owner');
        $fixture = $this->createProjectFixture($ownerId, 'DCN');
        $projectId = $fixture['project']->getId();
        $task = $this->createTaskViaApi('Decision HTTP task', [$projectId]);
        $taskId = $task['id'];
        $commentsPath = '/api/projects/tasks/' . $taskId . '/comments';

        $invalidDecisions = [
            ['decision' => []],
            ['decision' => ['type' => 'unknown']],
            ['decision' => ['type' => 'simple', 'options' => [['label' => 'A', 'text' => 'B']]]],
            ['decision' => ['type' => 'options']],
            ['decision' => ['type' => 'options', 'options' => []]],
            ['decision' => ['type' => 'options', 'options' => [['label' => 'A', 'text' => 'B'], ['label' => 'a', 'text' => 'C']]]],
            ['decision' => ['type' => 'options', 'options' => [['label' => str_repeat('x', 129), 'text' => 'B']]]],
            ['decision' => ['type' => 'options', 'options' => [['label' => 'A', 'text' => str_repeat('x', 129)]]]],
            ['decision' => ['type' => 'options', 'options' => array_map(
                static fn(int $index): array => ['label' => 'Label ' . $index, 'text' => 'Text ' . $index],
                range(1, 21),
            )]],
        ];
        foreach ($invalidDecisions as $payload) {
            $response = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, ['body' => 'Invalid'] + $payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
        }

        $simple = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            ['body' => 'Simple decision', 'decision' => ['type' => 'simple']],
        ));
        self::assertSame('simple', $simple['decision']['type']);
        self::assertSame('undecided', $simple['decision']['status']);
        self::assertTrue($simple['decision']['canDecide']);
        self::assertSame(
            ['Approve', 'Reject'],
            array_column($simple['decision']['options'], 'label'),
        );
        self::assertSame([null, null], array_column($simple['decision']['options'], 'text'));

        $options = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            [
                'body' => 'Options decision',
                'decision' => [
                    'type' => 'options',
                    'options' => [
                        ['label' => ' Alpha ', 'text' => ' First '],
                        ['label' => 'Beta', 'text' => 'Second'],
                    ],
                ],
            ],
        ));
        self::assertSame(['Alpha', 'Beta'], array_column($options['decision']['options'], 'label'));
        self::assertSame(['First', 'Second'], array_column($options['decision']['options'], 'text'));

        $patchWithDecision = $this->simulateApiRequest(
            HttpMethod::PATCH,
            $commentsPath . '/' . $simple['id'],
            ['body' => 'Changed', 'decision' => ['type' => 'simple']],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $patchWithDecision->getStatus());
        $patchWithNullDecision = $this->simulateApiRequest(
            HttpMethod::PATCH,
            $commentsPath . '/' . $simple['id'],
            ['body' => 'Changed', 'decision' => null],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $patchWithNullDecision->getStatus());

        $memberId = $this->loginTaskUser('decision-http-member');
        $this->addProjectMemberFixture($projectId, $memberId);
        $firstOptionId = $simple['decision']['options'][0]['id'];
        $resolved = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $simple['id'] . '/decision',
            ['optionId' => $firstOptionId],
        );
        self::assertSame(HttpStatus::OK, $resolved->getStatus());
        $resolvedComment = $this->decode($resolved);
        self::assertSame('decided', $resolvedComment['decision']['status']);
        self::assertSame($firstOptionId, $resolvedComment['decision']['chosenOptionId']);
        self::assertSame($memberId, $resolvedComment['decision']['decidedById']);
        self::assertFalse($resolvedComment['decision']['canDecide']);

        $again = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $simple['id'] . '/decision',
            ['optionId' => $simple['decision']['options'][1]['id']],
        );
        self::assertSame(HttpStatus::CONFLICT, $again->getStatus());

        $customComment = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            ['body' => 'Custom decision', 'decision' => ['type' => 'simple']],
        ));
        $custom = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $customComment['id'] . '/decision',
            ['customText' => '  Needs more work  '],
        ));
        self::assertCount(3, $custom['decision']['options']);
        self::assertSame('Custom decision', $custom['decision']['options'][2]['label']);
        self::assertSame('Needs more work', $custom['decision']['options'][2]['text']);
        self::assertSame($custom['decision']['options'][2]['id'], $custom['decision']['chosenOptionId']);

        $other = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            [
                'body' => 'Other decision',
                'decision' => [
                    'type' => 'options',
                    'options' => [['label' => 'Other', 'text' => 'Other text']],
                ],
            ],
        ));
        $conflictPayload = ['optionId' => $other['decision']['options'][0]['id']];
        $conflict = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $simple['id'] . '/decision',
            $conflictPayload,
        );
        self::assertSame(HttpStatus::CONFLICT, $conflict->getStatus());
        foreach ([
            ['optionId' => $other['decision']['options'][0]['id'], 'customText' => 'Both'],
            [],
            ['customText' => '   '],
            ['customText' => str_repeat('x', 129)],
        ] as $payload) {
            $response = $this->simulateApiRequest(
                HttpMethod::POST,
                $commentsPath . '/' . $simple['id'] . '/decision',
                $payload,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
        }

        $ordinary = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            ['body' => 'Ordinary comment'],
        ));
        $invalidChoice = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $ordinary['id'] . '/decision',
            ['customText' => 'Not a decision'],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $invalidChoice->getStatus());

        $unresolved = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            ['body' => 'Unresolved', 'decision' => ['type' => 'simple']],
        ));
        $wrongOption = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $unresolved['id'] . '/decision',
            ['optionId' => $other['decision']['options'][0]['id']],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $wrongOption->getStatus());
        $bothChoices = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $unresolved['id'] . '/decision',
            ['optionId' => $unresolved['decision']['options'][0]['id'], 'customText' => 'Both'],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $bothChoices->getStatus());
        $neitherChoice = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $unresolved['id'] . '/decision',
            [],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $neitherChoice->getStatus());
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::POST,
                $commentsPath . '/999999/decision',
                ['customText' => 'Missing'],
            )->getStatus(),
        );
        foreach (['abc', '0', '-1'] as $malformedId) {
            self::assertSame(
                HttpStatus::NOT_FOUND,
                $this->simulateApiRequest(
                    HttpMethod::POST,
                    $commentsPath . '/' . $malformedId . '/decision',
                    ['customText' => 'Missing'],
                )->getStatus(),
            );
        }

        $this->loginTaskUser('decision-http-stranger');
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::POST,
                $commentsPath . '/' . $unresolved['id'] . '/decision',
                ['customText' => 'Hidden'],
            )->getStatus(),
        );
    }

    public function testGetTaskAcceptsNumericAndProjectIdAndSupportsApiKeys(): void
    {
        $ownerId = $this->loginTaskUser('project-id');
        $fixture = $this->createProjectFixture($ownerId, 'PID', nextTaskNumber: 7);
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $task = $this->createTaskViaApi('Project ID lookup', [$projectId]);

        $numeric = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $task['id']);
        $byProjectId = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/PID-7');
        self::assertSame(HttpStatus::OK, $numeric->getStatus());
        self::assertSame(HttpStatus::OK, $byProjectId->getStatus());
        self::assertSame($task, $this->decode($numeric));
        self::assertSame($this->decode($numeric), $this->decode($byProjectId));
        $caseVariant = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/pid-7');
        self::assertSame(HttpStatus::OK, $caseVariant->getStatus());
        self::assertSame($this->decode($numeric), $this->decode($caseVariant));

        $apiKey = $this->apiKeyService->generateForUser($ownerId);
        $this->sessionService->destroySession();
        $headers = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey];
        $apiKeyResponse = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/PID-7',
            headers: $headers,
        );
        self::assertSame(HttpStatus::OK, $apiKeyResponse->getStatus());
        self::assertSame($task, $this->decode($apiKeyResponse));
    }

    public function testGetTaskRejectsUnknownMalformedAndOverflowIdentifiers(): void
    {
        $ownerId = $this->loginTaskUser('project-id-invalid');
        $fixture = $this->createProjectFixture($ownerId, 'PID', nextTaskNumber: 7);
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $this->createTaskViaApi('Known task', [$projectId]);

        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 1);
        foreach ([
            '999999',
            'PID-999',
            'abc',
            '0',
            '-1',
            '1.2',
            'PID-',
            'PID-0',
            'PID-01',
            'PID-1.2',
            'PID-' . $overflow,
            $overflow,
        ] as $identifier) {
            $response = $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/' . $identifier,
            );
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $identifier);
            self::assertNull($response->getContent(), $identifier);
        }
    }

    public function testProjectIdLookupRequiresTheRequestedMembershipToBeVisible(): void
    {
        $this->loginUser('project-id-owner', 'Project ID Owner');
        $owner = $this->sessionService->getUserData();
        self::assertNotNull($owner);
        $ownerId = $owner->id;
        $this->loginUser('project-id-member', 'Project ID Member');
        $member = $this->sessionService->getUserData();
        self::assertNotNull($member);
        $memberId = $member->id;
        $this->loginUser('project-id-other-owner', 'Other Project Owner');
        $otherOwner = $this->sessionService->getUserData();
        self::assertNotNull($otherOwner);
        $otherOwnerId = $otherOwner->id;
        $this->loginUser('project-id-stranger', 'Project ID Stranger');

        $visibleFixture = $this->createProjectFixture($ownerId, 'VIS');
        $hiddenFixture = $this->createProjectFixture($otherOwnerId, 'HID');
        $visibleProjectId = IdTestUtils::requireId($visibleFixture['project']->getId());
        $hiddenProjectId = IdTestUtils::requireId($hiddenFixture['project']->getId());
        $task = $this->createTaskFixture('Shared task', 5);
        $taskId = IdTestUtils::requireId($task->getId());
        $this->addTaskToProjectFixture(
            $visibleProjectId,
            $taskId,
            $visibleFixture['states']['TODO']->getId(),
            'VIS-1',
        );
        $this->addTaskToProjectFixture(
            $hiddenProjectId,
            $taskId,
            $hiddenFixture['states']['TODO']->getId(),
            'HID-1',
        );
        $this->addProjectMemberFixture($visibleProjectId, $memberId);

        $this->loginUser('project-id-owner', 'Project ID Owner');
        $ownerNumeric = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $taskId);
        $ownerByProjectId = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/VIS-1');
        self::assertSame(HttpStatus::OK, $ownerNumeric->getStatus());
        self::assertSame(HttpStatus::OK, $ownerByProjectId->getStatus());
        self::assertSame($this->decode($ownerNumeric), $this->decode($ownerByProjectId));
        self::assertCount(1, $this->decode($ownerByProjectId)['projects']);
        self::assertSame('VIS-1', $this->decode($ownerByProjectId)['projects'][0]['projectIdValue']);
        $hiddenFromOwner = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/HID-1');
        self::assertSame(HttpStatus::NOT_FOUND, $hiddenFromOwner->getStatus());
        self::assertNull($hiddenFromOwner->getContent());

        $this->loginUser('project-id-member', 'Project ID Member');
        $memberByProjectId = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/VIS-1');
        self::assertSame(HttpStatus::OK, $memberByProjectId->getStatus());
        self::assertSame($this->decode($ownerByProjectId), $this->decode($memberByProjectId));
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/HID-1')->getStatus(),
        );

        $this->loginUser('project-id-other-owner', 'Other Project Owner');
        $otherNumeric = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $taskId);
        $otherByProjectId = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/HID-1');
        self::assertSame(HttpStatus::OK, $otherNumeric->getStatus());
        self::assertSame(HttpStatus::OK, $otherByProjectId->getStatus());
        self::assertSame($this->decode($otherNumeric), $this->decode($otherByProjectId));
        self::assertSame('HID-1', $this->decode($otherByProjectId)['projects'][0]['projectIdValue']);
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/VIS-1')->getStatus(),
        );

        $this->loginUser('project-id-stranger', 'Project ID Stranger');
        foreach (['VIS-1', 'HID-1', (string)$taskId] as $identifier) {
            $response = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $identifier);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $identifier);
            self::assertNull($response->getContent(), $identifier);
        }
    }

    private function loginTaskUser(string $prefix): int
    {
        $this->loginUser($prefix . '-' . bin2hex(random_bytes(4)), 'Task Controller User');
        $user = $this->sessionService->getUserData();
        self::assertNotNull($user);
        return $user->id;
    }

    /** @param list<int> $projectIds @param array<string, mixed> $overrides */
    private function createTaskViaApi(
        string $title,
        array  $projectIds,
        array  $overrides = [],
    ): array
    {
        $response = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
            'title' => $title,
            'description' => '',
            'priority' => 5,
            'projectIds' => $projectIds,
            ...$overrides,
        ]);
        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        return $this->decode($response);
    }

    private function transitionState(int $projectId, int $taskId, ?int $stateId): Response
    {
        return $this->transitionStateBetween(
            HttpMethod::POST,
            $projectId,
            $taskId,
            $stateId,
        );
    }

    private function transitionStateBetween(
        HttpMethod $method,
        int        $projectId,
        int        $taskId,
        ?int       $stateId,
    ): Response
    {
        return $this->simulateApiRequest(
            $method,
            '/api/projects/' . $projectId . '/tasks/' . $taskId . '/state',
            ['stateId' => $stateId],
        );
    }

    /** @param array<string, string> $query @return array<string, mixed> */
    private function searchTasks(array $query): array
    {
        $response = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/search', $query);
        self::assertSame(HttpStatus::OK, $response->getStatus());
        return $this->decode($response);
    }

    /** @param array<string, mixed> $params @param array<string, string> $headers */
    private function simulateApiRequest(
        HttpMethod $method,
        string     $path,
        array      $params = [],
        array      $headers = [],
    ): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: $method,
            headers: $headers,
            postParams: in_array($method, [HttpMethod::POST, HttpMethod::PATCH], true) ? $params : null,
            getParams: $method === HttpMethod::GET ? $params : null,
        ));
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        $decoded = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    private function findField(array $fields, ?int $fieldId): array
    {
        foreach ($fields as $field) {
            if ($field['id'] === $fieldId) {
                return $field;
            }
        }
        self::fail('Field not found in available fields.');
    }
}

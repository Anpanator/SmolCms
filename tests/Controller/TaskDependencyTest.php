<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Service\DB\TaskDependencyEntityService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TaskControllerTestTrait;

class TaskDependencyTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use TaskControllerTestTrait;

    #[Autowire]
    private TaskDependencyEntityService $taskDependencyEntityService;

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
}

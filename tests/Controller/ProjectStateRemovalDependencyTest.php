<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ProjectStateEntityService;
use SmolCms\Service\DB\ProjectTaskEntityService;
use SmolCms\Service\DB\TaskDependencyEntityService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;

class ProjectStateRemovalDependencyTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private TaskService $taskService;

    #[Autowire]
    private ProjectTaskEntityService $projectTaskEntityService;

    #[Autowire]
    private TaskDependencyEntityService $taskDependencyEntityService;

    #[Autowire]
    private ProjectStateEntityService $projectStateEntityService;

    public function testHiddenDependencyBlocksBulkRemovalWithoutPartialWrites(): void
    {
        $ownerLogin = 'state-removal-hidden-owner';
        $memberLogin = 'state-removal-hidden-member';
        $ownerId = $this->loginAs($ownerLogin);
        $memberId = $this->loginAs($memberLogin);
        $visible = $this->createProjectFixture($ownerId, 'VSB');
        $hidden = $this->createProjectFixture($ownerId, 'HIDB');
        $visibleProjectId = IdTestUtils::requireId($visible['project']->getId());
        $hiddenProjectId = IdTestUtils::requireId($hidden['project']->getId());
        $refinementId = IdTestUtils::requireId($visible['states']['Refinement']->getId());
        $doneId = IdTestUtils::requireId($visible['states']['Done']->getId());
        $todoId = IdTestUtils::requireId($visible['states']['TODO']->getId());
        $hiddenRefinementId = IdTestUtils::requireId($hidden['states']['Refinement']->getId());
        $hiddenDoneId = IdTestUtils::requireId($hidden['states']['Done']->getId());
        $hiddenTodoId = IdTestUtils::requireId($hidden['states']['TODO']->getId());

        $blocked = $this->taskService->createTask(
            $ownerId,
            'Blocked task',
            '',
            5,
            [$visibleProjectId],
            initialStates: [$visibleProjectId => $refinementId],
        );
        $plain = $this->taskService->createTask(
            $ownerId,
            'Plain task',
            '',
            5,
            [$visibleProjectId],
            initialStates: [$visibleProjectId => $refinementId],
        );
        $blocker = $this->taskService->createTask(
            $ownerId,
            'Hidden unfinished blocker',
            '',
            5,
            [$hiddenProjectId],
        );
        $blockedId = IdTestUtils::requireId($blocked['id']);
        $plainId = IdTestUtils::requireId($plain['id']);
        $blockerId = IdTestUtils::requireId($blocker['id']);
        $this->taskService->addDependency($ownerId, $blockedId, $blockerId);
        $this->addProjectMemberFixture($visibleProjectId, $memberId);

        $before = $this->decode($this->request(HttpMethod::GET, '/api/projects/tasks/' . $blockedId));
        self::assertSame(1, $before['hiddenDependencyCount']);
        self::assertSame([], $before['dependencies']);
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->request(HttpMethod::GET, '/api/projects/tasks/' . $blockerId)->getStatus(),
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->request(HttpMethod::POST, '/api/projects/tasks/' . $blockerId . '/projects', [
                'projectId' => $visibleProjectId,
            ])->getStatus(),
        );
        self::assertSame(
            HttpStatus::CONFLICT,
            $this->transition($visibleProjectId, $blockedId, $doneId)->getStatus(),
        );
        self::assertSame($refinementId, $this->membershipState($visibleProjectId, $blockedId));
        self::assertSame($hiddenTodoId, $this->membershipState($hiddenProjectId, $blockerId));

        $removed = $this->removeState($visibleProjectId, $refinementId, $doneId);
        self::assertSame(HttpStatus::CONFLICT, $removed->getStatus());
        self::assertNull($removed->getContent());
        self::assertNotNull($this->projectStateEntityService->findOneForProject($visibleProjectId, $refinementId));
        self::assertSame($refinementId, $this->membershipState($visibleProjectId, $blockedId));
        self::assertSame($refinementId, $this->membershipState($visibleProjectId, $plainId));
        self::assertSame($hiddenTodoId, $this->membershipState($hiddenProjectId, $blockerId));
        self::assertNotNull($this->taskDependencyEntityService->findOne($blockedId, $blockerId));

        $after = $this->decode($this->request(HttpMethod::GET, '/api/projects/tasks/' . $blockedId));
        self::assertSame('Refinement', $after['projects'][0]['stateName']);
        self::assertSame(1, $after['hiddenDependencyCount']);
        self::assertSame([], $after['dependencies']);

        $outsiderLogin = 'state-removal-hidden-outsider';
        $this->loginAs($outsiderLogin);
        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->removeState($visibleProjectId, $refinementId, $doneId)->getStatus(),
        );
        $this->loginAs($memberLogin);
        self::assertSame(
            HttpStatus::CONFLICT,
            $this->removeState($visibleProjectId, $todoId, $doneId)->getStatus(),
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->removeState($visibleProjectId, $hiddenRefinementId, $doneId)->getStatus(),
        );
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->removeState($visibleProjectId, $refinementId, $hiddenDoneId)->getStatus(),
        );
        self::assertSame($refinementId, $this->membershipState($visibleProjectId, $blockedId));
        self::assertSame($refinementId, $this->membershipState($visibleProjectId, $plainId));
        self::assertNotNull($this->projectStateEntityService->findOneForProject($visibleProjectId, $refinementId));
    }

    public function testBulkRemovalChecksVisibleBlockersAndAllowsDoneBlockers(): void
    {
        $ownerLogin = 'state-removal-visible-owner';
        $memberLogin = 'state-removal-visible-member';
        $ownerId = $this->loginAs($ownerLogin);
        $memberId = $this->loginAs($memberLogin);

        $blockedProject = $this->createProjectFixture($ownerId, 'VUB');
        $blockedProjectId = IdTestUtils::requireId($blockedProject['project']->getId());
        $blockedRefinementId = IdTestUtils::requireId($blockedProject['states']['Refinement']->getId());
        $blockedTodoId = IdTestUtils::requireId($blockedProject['states']['TODO']->getId());
        $blockedDoneId = IdTestUtils::requireId($blockedProject['states']['Done']->getId());
        $blocker = $this->taskService->createTask($ownerId, 'Visible TODO blocker', '', 5, [$blockedProjectId]);
        $blocked = $this->taskService->createTask(
            $ownerId,
            'Visible blocked task',
            '',
            5,
            [$blockedProjectId],
            initialStates: [$blockedProjectId => $blockedRefinementId],
        );
        $blockerId = IdTestUtils::requireId($blocker['id']);
        $blockedId = IdTestUtils::requireId($blocked['id']);
        $this->taskService->addDependency($ownerId, $blockedId, $blockerId);
        $this->addProjectMemberFixture($blockedProjectId, $memberId);

        $doneProject = $this->createProjectFixture($ownerId, 'VDB');
        $doneProjectId = IdTestUtils::requireId($doneProject['project']->getId());
        $doneRefinementId = IdTestUtils::requireId($doneProject['states']['Refinement']->getId());
        $doneStateId = IdTestUtils::requireId($doneProject['states']['Done']->getId());
        $doneBlocker = $this->taskService->createTask(
            $ownerId,
            'Visible Done blocker',
            '',
            5,
            [$doneProjectId],
            initialStates: [$doneProjectId => $doneStateId],
        );
        $doneBlocked = $this->taskService->createTask(
            $ownerId,
            'Done blocked task',
            '',
            5,
            [$doneProjectId],
            initialStates: [$doneProjectId => $doneRefinementId],
        );
        $doneBlockerId = IdTestUtils::requireId($doneBlocker['id']);
        $doneBlockedId = IdTestUtils::requireId($doneBlocked['id']);
        $this->taskService->addDependency($ownerId, $doneBlockedId, $doneBlockerId);
        $this->addProjectMemberFixture($doneProjectId, $memberId);

        $rejected = $this->removeState($blockedProjectId, $blockedRefinementId, $blockedDoneId);
        self::assertSame(HttpStatus::CONFLICT, $rejected->getStatus());
        self::assertSame($blockedRefinementId, $this->membershipState($blockedProjectId, $blockedId));
        self::assertSame($blockedTodoId, $this->membershipState($blockedProjectId, $blockerId));
        self::assertNotNull($this->projectStateEntityService->findOneForProject($blockedProjectId, $blockedRefinementId));

        $allowed = $this->removeState($doneProjectId, $doneRefinementId, $doneStateId);
        self::assertSame(HttpStatus::OK, $allowed->getStatus());
        self::assertNull($this->projectStateEntityService->findOneForProject($doneProjectId, $doneRefinementId));
        self::assertSame($doneStateId, $this->membershipState($doneProjectId, $doneBlockedId));
        self::assertSame($doneStateId, $this->membershipState($doneProjectId, $doneBlockerId));
        self::assertNotNull($this->taskDependencyEntityService->findOne($doneBlockedId, $doneBlockerId));
    }

    public function testPreWipBulkRemovalRemainsAllowedWithHiddenDependency(): void
    {
        $ownerLogin = 'state-removal-prewip-owner';
        $memberLogin = 'state-removal-prewip-member';
        $ownerId = $this->loginAs($ownerLogin);
        $memberId = $this->loginAs($memberLogin);
        $visible = $this->createProjectFixture($ownerId, 'VPW');
        $hidden = $this->createProjectFixture($ownerId, 'HPW');
        $visibleProjectId = IdTestUtils::requireId($visible['project']->getId());
        $hiddenProjectId = IdTestUtils::requireId($hidden['project']->getId());
        $refinementId = IdTestUtils::requireId($visible['states']['Refinement']->getId());
        $todoId = IdTestUtils::requireId($visible['states']['TODO']->getId());
        $hiddenTodoId = IdTestUtils::requireId($hidden['states']['TODO']->getId());

        $blocked = $this->taskService->createTask(
            $ownerId,
            'Pre-WIP blocked task',
            '',
            5,
            [$visibleProjectId],
            initialStates: [$visibleProjectId => $refinementId],
        );
        $blocker = $this->taskService->createTask($ownerId, 'Hidden pre-WIP blocker', '', 5, [$hiddenProjectId]);
        $blockedId = IdTestUtils::requireId($blocked['id']);
        $blockerId = IdTestUtils::requireId($blocker['id']);
        $this->taskService->addDependency($ownerId, $blockedId, $blockerId);
        $this->addProjectMemberFixture($visibleProjectId, $memberId);

        $allowed = $this->removeState($visibleProjectId, $refinementId, $todoId);
        self::assertSame(HttpStatus::OK, $allowed->getStatus());
        self::assertNull($this->projectStateEntityService->findOneForProject($visibleProjectId, $refinementId));
        self::assertSame($todoId, $this->membershipState($visibleProjectId, $blockedId));
        self::assertSame($hiddenTodoId, $this->membershipState($hiddenProjectId, $blockerId));
        self::assertNotNull($this->taskDependencyEntityService->findOne($blockedId, $blockerId));
    }

    private function loginAs(string $loginName): int
    {
        $this->loginUser($loginName, 'State Removal User');
        $user = $this->sessionService->getUserData();
        self::assertNotNull($user);
        return IdTestUtils::requireId($user->id);
    }

    private function request(HttpMethod $method, string $path, array $params = []): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: $method,
            postParams: in_array($method, [HttpMethod::POST, HttpMethod::PATCH], true) ? $params : null,
            getParams: $method === HttpMethod::GET ? $params : null,
        ));
    }

    private function removeState(int $projectId, int $stateId, int $replacementStateId): Response
    {
        return $this->request(HttpMethod::POST, '/api/projects/' . $projectId . '/states/remove', [
            'stateId' => $stateId,
            'replacementStateId' => $replacementStateId,
        ]);
    }

    private function transition(int $projectId, int $taskId, int $stateId): Response
    {
        return $this->request(HttpMethod::POST, '/api/projects/' . $projectId . '/tasks/' . $taskId . '/state', [
            'stateId' => $stateId,
        ]);
    }

    private function membershipState(int $projectId, int $taskId): ?int
    {
        return $this->projectTaskEntityService->findOne($projectId, $taskId)?->getStateId();
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        $decoded = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }
}

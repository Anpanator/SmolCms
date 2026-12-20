<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;

final class SuggestControllerTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;

    #[Autowire]
    private UserService $userService;

    public function testProjectListQueryValidationTrimmingAndNoQueryCompatibility(): void
    {
        $ownerId = $this->login('project-owner');
        $project = $this->createProjectFixture($ownerId, 'CTL', name: 'Controller Straße');
        $projectId = IdTestUtils::requireId($project['project']->getId());

        $withoutQuery = $this->get('/api/projects');
        self::assertSame(HttpStatus::OK, $withoutQuery->getStatus());
        $nullQuery = $this->get('/api/projects', ['q' => null]);
        self::assertSame(HttpStatus::OK, $nullQuery->getStatus());
        self::assertSame($this->decode($withoutQuery), $this->decode($nullQuery));
        self::assertSame(['owned', 'assigned'], array_keys($this->decode($withoutQuery)));

        $match = $this->get('/api/projects', ['q' => '  STRASSE  ']);
        self::assertSame(HttpStatus::OK, $match->getStatus());
        self::assertSame([$projectId], array_column($this->decode($match)['owned'], 'id'));
        self::assertSame([], $this->decode($match)['assigned']);

        foreach (['', ' ', 'ab', str_repeat('x', 101)] as $invalidQuery) {
            $response = $this->get('/api/projects', ['q' => $invalidQuery]);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), $invalidQuery);
            self::assertNull($response->getContent());
        }
        foreach (['abc', str_repeat('x', 100)] as $validQuery) {
            self::assertSame(
                HttpStatus::OK,
                $this->get('/api/projects', ['q' => $validQuery])->getStatus(),
                $validQuery,
            );
        }
    }

    public function testTaskSuggestValidationRouteOrderAndSafeShape(): void
    {
        $ownerId = $this->login('task-owner');
        $project = $this->createProjectFixture($ownerId, 'VIS', name: 'Visible');
        $projectId = IdTestUtils::requireId($project['project']->getId());
        $task = $this->createTaskFixture('Shared Straße', 5);
        $taskId = IdTestUtils::requireId($task->getId());
        $this->addTaskToProjectFixture(
            $projectId,
            $taskId,
            $project['states']['TODO']->getId(),
            'VIS-1',
        );

        foreach ([[], ['q' => null], ['q' => ''], ['q' => ' '], ['q' => 'ab'], ['q' => str_repeat('x', 256)]] as $query) {
            $response = $this->get('/api/projects/tasks/suggest', $query);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), json_encode($query));
            self::assertNull($response->getContent());
        }

        $response = $this->get('/api/projects/tasks/suggest', ['q' => '  vis-1  ']);
        self::assertSame(
            HttpStatus::OK,
            $response->getStatus(),
            'The static suggest route must win over /api/projects/tasks/{taskId}.',
        );
        $data = $this->decode($response);
        self::assertSame(['tasks'], array_keys($data));
        self::assertCount(1, $data['tasks']);
        self::assertSame(['id', 'title', 'projects'], array_keys($data['tasks'][0]));
        self::assertSame($taskId, $data['tasks'][0]['id']);
        self::assertSame('Shared Straße', $data['tasks'][0]['title']);
        self::assertSame(
            [['projectId' => $projectId, 'projectName' => 'Visible', 'projectIdValue' => 'VIS-1']],
            $data['tasks'][0]['projects'],
        );
        self::assertArrayNotHasKey('description', $data['tasks'][0]);
        self::assertArrayNotHasKey('fieldValues', $data['tasks'][0]);

        $unicode = $this->get('/api/projects/tasks/suggest', ['q' => 'STRASSE']);
        self::assertSame(HttpStatus::OK, $unicode->getStatus());
        self::assertSame([$taskId], array_column($this->decode($unicode)['tasks'], 'id'));
    }

    public function testSuggestionHttpVisibilityIncludesSharedTasksWithoutHiddenLabels(): void
    {
        $ownerId = $this->login('visibility-owner');
        $memberId = $this->login('visibility-member');
        $this->login('visibility-stranger');
        $hidden = $this->createProjectFixture($ownerId, 'HID', name: 'Alpha Hidden');
        $visible = $this->createProjectFixture($ownerId, 'VIS', name: 'Zulu Visible');
        $hiddenProjectId = IdTestUtils::requireId($hidden['project']->getId());
        $visibleProjectId = IdTestUtils::requireId($visible['project']->getId());
        $this->addProjectMemberFixture($visibleProjectId, $memberId);
        $task = $this->createTaskFixture('Shared task', 5);
        $taskId = IdTestUtils::requireId($task->getId());
        $this->addTaskToProjectFixture($hiddenProjectId, $taskId, $hidden['states']['TODO']->getId(), 'HID-1');
        $this->addTaskToProjectFixture($visibleProjectId, $taskId, $visible['states']['TODO']->getId(), 'VIS-1');

        $this->login('visibility-member');
        $memberResult = $this->get('/api/projects/tasks/suggest', ['q' => 'shared']);
        self::assertSame(HttpStatus::OK, $memberResult->getStatus());
        $memberData = $this->decode($memberResult);
        self::assertSame([$taskId], array_column($memberData['tasks'], 'id'));
        self::assertSame(
            [['projectId' => $visibleProjectId, 'projectName' => 'Zulu Visible', 'projectIdValue' => 'VIS-1']],
            $memberData['tasks'][0]['projects'],
        );
        self::assertSame(
            [],
            $this->decode($this->get('/api/projects/tasks/suggest', ['q' => 'hid-1']))['tasks'],
        );
        self::assertSame(
            ['owned' => [], 'assigned' => []],
            $this->decode($this->get('/api/projects', ['q' => 'hidden'])),
        );

        $this->login('visibility-stranger');
        self::assertSame(
            [],
            $this->decode($this->get('/api/projects/tasks/suggest', ['q' => 'shared']))['tasks'],
        );
        self::assertSame(
            ['owned' => [], 'assigned' => []],
            $this->decode($this->get('/api/projects', ['q' => 'visible'])),
        );

        $this->login('visibility-owner');
        $ownerData = $this->decode($this->get('/api/projects/tasks/suggest', ['q' => 'hid-1']));
        self::assertSame([$taskId], array_column($ownerData['tasks'], 'id'));
        self::assertSame(
            ['Alpha Hidden', 'Zulu Visible'],
            array_column($ownerData['tasks'][0]['projects'], 'projectName'),
        );
    }

    /** @param array<string, mixed> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: HttpMethod::GET,
            getParams: $query,
        ));
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        self::assertIsString($response->getContent());
        $decoded = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    private function login(string $suffix): int
    {
        $loginName = 'suggest-controller-' . $suffix;
        $this->loginUser($loginName, 'Suggest Controller User');
        return IdTestUtils::requireId($this->userService->findOneByLoginName($loginName)?->getId());
    }
}

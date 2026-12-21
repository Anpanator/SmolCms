<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TaskControllerTestTrait;

class TaskCrudLookupTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use TaskControllerTestTrait;

    #[Autowire]
    private ApiKeyService $apiKeyService;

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

    public function testUpdateAllowsEmptyTitleAndTrimsWhitespace(): void
    {
        $ownerId = $this->loginTaskUser('empty-title-update');
        $fixture = $this->createProjectFixture($ownerId, 'ETU');
        $projectId = $fixture['project']->getId();
        $task = $this->createTaskViaApi('Named task', [$projectId]);

        $cleared = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $task['id'],
            ['revision' => 1, 'title' => '   '],
        );
        self::assertSame(HttpStatus::OK, $cleared->getStatus());
        $clearedDetail = $this->decode($cleared);
        self::assertSame('', $clearedDetail['title']);
        self::assertSame(2, $clearedDetail['revision']);

        $described = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $task['id'],
            ['revision' => 2, 'description' => 'Description stays'],
        );
        self::assertSame(HttpStatus::OK, $described->getStatus());
        $describedDetail = $this->decode($described);
        self::assertSame('', $describedDetail['title']);
        self::assertSame('Description stays', $describedDetail['description']);
        self::assertSame(3, $describedDetail['revision']);

        $tooLong = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $task['id'],
            ['revision' => 3, 'title' => str_repeat('x', 256)],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $tooLong->getStatus());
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
}

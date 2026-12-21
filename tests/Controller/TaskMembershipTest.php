<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TaskControllerTestTrait;

class TaskMembershipTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use TaskControllerTestTrait;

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
}

<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TaskControllerTestTrait;

class TaskStateTransitionTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use TaskControllerTestTrait;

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
}

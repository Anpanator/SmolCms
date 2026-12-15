<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use SmolCms\Data\Business\Service;
use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\DB\ProjectMemberEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\ProjectAccessService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TestServices\ProjectAccessRaceHook;
use SmolCms\TestUtils\TestServices\RacingProjectAccessService;
use SmolCms\TestUtils\UserFixtureTrait;

class TaskServiceSequenceRaceTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    private static ProjectAccessRaceHook $hook;

    #[Autowire]
    private TaskService $taskService;

    #[Autowire]
    private ProjectEntityService $projectEntityService;

    public static function setUpBeforeClass(): void
    {
        self::$hook = new ProjectAccessRaceHook();
        parent::setUpBeforeClass();
        self::registerTestServices(
            new Service(
                identifier: ProjectAccessService::class,
                class: RacingProjectAccessService::class,
                parameters: [
                    ProjectEntityService::class,
                    ProjectMemberEntityService::class,
                    UserService::class,
                    self::$hook,
                ],
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$hook->setAfterListVisibleProjects(null);
    }

    public function testCreateTaskAllocatesFromFreshProjectAndPreservesConcurrentChanges(): void
    {
        $owner = $this->createUserFixture('task-sequence-create-owner', 'Task Test User');
        $fixture = $this->createProjectFixture($owner->getId(), 'SEQ', nextTaskNumber: 5, name: 'Original');
        $projectId = $fixture['project']->getId();

        self::$hook->setAfterListVisibleProjects(function () use ($projectId): void {
            $project = $this->projectEntityService->findOneById($projectId);
            self::assertNotNull($project);
            $project->setName('Concurrently renamed');
            $project->setNextTaskNumber($project->getNextTaskNumber() + 10);
            $this->projectEntityService->update($project);
        });

        $detail = $this->taskService->createTask(
            $owner->getId(),
            'Racing create',
            '',
            5,
            [$projectId],
        );

        self::assertSame('SEQ-15', $detail['projects'][0]['projectIdValue']);
        $project = $this->projectEntityService->findOneById($projectId);
        self::assertNotNull($project);
        self::assertSame('Concurrently renamed', $project->getName());
        self::assertSame(16, $project->getNextTaskNumber());
    }

    public function testAddProjectAllocatesFromFreshProjectAndPreservesConcurrentChanges(): void
    {
        $owner = $this->createUserFixture('task-sequence-add-owner', 'Task Test User');
        $first = $this->createProjectFixture($owner->getId(), 'FST');
        $second = $this->createProjectFixture($owner->getId(), 'SND', nextTaskNumber: 5, name: 'Second original');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();
        $task = $this->taskService->createTask($owner->getId(), 'Existing task', '', 5, [$firstProjectId]);

        self::$hook->setAfterListVisibleProjects(function () use ($secondProjectId): void {
            $project = $this->projectEntityService->findOneById($secondProjectId);
            self::assertNotNull($project);
            $project->setName('Second concurrently renamed');
            $project->setNextTaskNumber($project->getNextTaskNumber() + 10);
            $this->projectEntityService->update($project);
        });

        $detail = $this->taskService->addProject($owner->getId(), $task['id'], $secondProjectId);

        $membership = ($detail['projects']
            |> array_filter(?, static fn(array $project): bool => $project['projectId'] === $secondProjectId)
            |> array_values(...))[0];
        self::assertSame('SND-15', $membership['projectIdValue']);
        $project = $this->projectEntityService->findOneById($secondProjectId);
        self::assertNotNull($project);
        self::assertSame('Second concurrently renamed', $project->getName());
        self::assertSame(16, $project->getNextTaskNumber());
    }
}

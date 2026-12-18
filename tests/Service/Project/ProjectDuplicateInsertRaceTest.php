<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use DateTime;
use PDO;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Persistence\ProjectEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Exception\ProjectTaskConflictException;
use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\Project\Exception\ProjectConflictException;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\UserFixtureTrait;
use Throwable;

/**
 * Simulates a concurrent duplicate insert winning after the application's
 * duplicate pre-check, so the insert fails only at the unique constraint.
 */
class ProjectDuplicateInsertRaceTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    #[Autowire]
    private ProjectService $projectService;

    #[Autowire]
    private TaskService $taskService;

    #[Autowire]
    private ProjectEntityService $projectEntityService;

    #[Autowire]
    private PDO $pdo;

    public function testConcurrentDuplicateMemberInsertReturnsConflict(): void
    {
        $owner = $this->createUserFixture($this->uniqueLogin('member-race-owner'), 'Race Owner');
        $member = $this->createUserFixture($this->uniqueLogin('member-race-member'), 'Race Member');
        $projectId = $this->createProjectFixture($owner->getId(), 'MBR')['project']->getId();
        $trigger = $this->createUniqueTrigger(
            'project_member',
            "NEW.project_id = $projectId AND NEW.user_id = {$member->getId()}",
            'project_member.project_id, project_member.user_id',
        );

        try {
            $exception = $this->captureThrowable(
                fn() => $this->projectService->addMember($owner->getId(), $projectId, $member->getId()),
            );
            self::assertInstanceOf(ProjectConflictException::class, $exception);
            self::assertSame(HttpStatus::CONFLICT, $exception->getStatus());
            self::assertSame('The user is already assigned to this project.', $exception->getMessage());
        } finally {
            $this->dropTrigger($trigger);
        }

        self::assertSame(
            [],
            array_column($this->projectService->getProjectDetail($owner->getId(), $projectId)['project']['members'], 'id'),
        );
        $this->projectService->addMember($owner->getId(), $projectId, $member->getId());
        $duplicate = $this->captureThrowable(
            fn() => $this->projectService->addMember($owner->getId(), $projectId, $member->getId()),
        );
        self::assertInstanceOf(ProjectConflictException::class, $duplicate);
        self::assertSame(HttpStatus::CONFLICT, $duplicate->getStatus());
        self::assertSame('The user is already assigned to this project.', $duplicate->getMessage());
    }

    public function testConcurrentDuplicateStateNameInsertReturnsConflict(): void
    {
        $owner = $this->createUserFixture($this->uniqueLogin('state-name-race-owner'), 'State Owner');
        $projectId = $this->createProjectFixture($owner->getId(), 'STN')['project']->getId();
        $trigger = $this->createUniqueTrigger(
            'project_state',
            "NEW.project_id = $projectId AND NEW.name = 'Race State'",
            'project_state.project_id, project_state.name',
        );

        try {
            $exception = $this->captureThrowable(
                fn() => $this->projectService->createState($owner->getId(), $projectId, 'Race State'),
            );
            self::assertInstanceOf(ProjectConflictException::class, $exception);
            self::assertSame(HttpStatus::CONFLICT, $exception->getStatus());
            self::assertSame(
                'A state with this name already exists in the project.',
                $exception->getMessage(),
            );
        } finally {
            $this->dropTrigger($trigger);
        }

        self::assertNotContains(
            'Race State',
            array_column($this->projectService->getStates($owner->getId(), $projectId), 'name'),
        );
    }

    public function testConcurrentDuplicateMandatoryStateKindInsertReturnsConflict(): void
    {
        $owner = $this->createUserFixture($this->uniqueLogin('state-kind-race-owner'), 'State Kind Owner');
        $project = new ProjectEntity(
            id: null,
            name: 'State kind race project',
            slug: 'state-kind-race-' . bin2hex(random_bytes(4)),
            taskShort: 'SKR',
            ownerId: $owner->getId(),
            nextTaskNumber: 1,
            created: new DateTime(),
        );
        $this->projectEntityService->saveAsNew($project);
        $projectId = $project->getId();
        $trigger = $this->createUniqueTrigger(
            'project_state',
            "NEW.project_id = $projectId AND NEW.kind = 'wip'",
            'project_state.project_id, project_state.kind',
        );

        try {
            $exception = $this->captureThrowable(
                fn() => $this->projectService->createState(
                    $owner->getId(),
                    $projectId,
                    'Racing WIP',
                    ProjectStateKind::WIP,
                ),
            );
            self::assertInstanceOf(ProjectConflictException::class, $exception);
            self::assertSame(HttpStatus::CONFLICT, $exception->getStatus());
            self::assertSame(
                'This mandatory state kind already exists in the project.',
                $exception->getMessage(),
            );
        } finally {
            $this->dropTrigger($trigger);
        }

        self::assertSame([], $this->projectService->getStates($owner->getId(), $projectId));
    }

    public function testConcurrentDuplicateFieldNameInsertReturnsConflict(): void
    {
        $owner = $this->createUserFixture($this->uniqueLogin('field-race-owner'), 'Field Owner');
        $projectId = $this->createProjectFixture($owner->getId(), 'FLD')['project']->getId();
        $trigger = $this->createUniqueTrigger(
            'project_task_field',
            "NEW.project_id = $projectId AND NEW.name = 'Race Field'",
            'project_task_field.project_id, project_task_field.name',
        );

        try {
            $exception = $this->captureThrowable(
                fn() => $this->projectService->createField(
                    $owner->getId(),
                    $projectId,
                    'Race Field',
                    ProjectFieldType::TEXT,
                    null,
                    false,
                ),
            );
            self::assertInstanceOf(ProjectConflictException::class, $exception);
            self::assertSame(HttpStatus::CONFLICT, $exception->getStatus());
            self::assertSame(
                'A field with this name already exists in the project.',
                $exception->getMessage(),
            );
        } finally {
            $this->dropTrigger($trigger);
        }

        self::assertSame(
            [],
            $this->projectService->getProjectDetail($owner->getId(), $projectId)['project']['fields'],
        );
    }

    public function testConcurrentDuplicateTaskMembershipInsertReturnsConflict(): void
    {
        $owner = $this->createUserFixture($this->uniqueLogin('task-membership-race-owner'), 'Task Owner');
        $first = $this->createProjectFixture($owner->getId(), 'FRS');
        $second = $this->createProjectFixture($owner->getId(), 'SND', nextTaskNumber: 5);
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Racing membership',
            '',
            5,
            [$firstProjectId],
        );
        $taskId = $task['id'];
        $trigger = $this->createUniqueTrigger(
            'project_task',
            "NEW.project_id = $secondProjectId AND NEW.task_id = $taskId",
            'project_task.project_id, project_task.task_id',
        );

        try {
            $exception = $this->captureThrowable(
                fn() => $this->taskService->addProject($owner->getId(), $taskId, $secondProjectId),
            );
            self::assertInstanceOf(ProjectTaskConflictException::class, $exception);
            self::assertSame(HttpStatus::CONFLICT, $exception->getStatus());
            self::assertSame('Task already belongs to the project.', $exception->getMessage());
        } finally {
            $this->dropTrigger($trigger);
        }

        self::assertCount(1, $this->taskService->getTask($owner->getId(), $taskId)['projects']);
        self::assertSame(
            5,
            $this->projectEntityService->findOneById($secondProjectId)?->getNextTaskNumber(),
        );
    }

    public function testConcurrentDuplicateProjectShortInsertReturnsConflict(): void
    {
        $owner = $this->createUserFixture($this->uniqueLogin('project-short-race-owner'), 'Project Owner');
        $trigger = $this->createUniqueTrigger(
            'project',
            "NEW.task_short = 'RACE'",
            'project.task_short',
        );

        try {
            $exception = $this->captureThrowable(
                fn() => $this->projectService->createProject(
                    $owner->getId(),
                    'Race project',
                    'race-project',
                    'race',
                ),
            );
            self::assertInstanceOf(ProjectConflictException::class, $exception);
            self::assertSame(HttpStatus::CONFLICT, $exception->getStatus());
            self::assertSame('A project with this task short already exists.', $exception->getMessage());
        } finally {
            $this->dropTrigger($trigger);
        }

        self::assertSame([], $this->projectService->listVisibleProjects($owner->getId())['owned']);
    }

    public function testConcurrentDuplicateProjectIdInsertReturnsProjectIdConflict(): void
    {
        $owner = $this->createUserFixture($this->uniqueLogin('project-id-race-owner'), 'Task Owner');
        $first = $this->createProjectFixture($owner->getId(), 'FRS');
        $second = $this->createProjectFixture($owner->getId(), 'SND', nextTaskNumber: 5);
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Existing task for Project ID race',
            '',
            5,
            [$firstProjectId],
        );
        $trigger = $this->createUniqueTrigger(
            'project_task',
            "NEW.project_id = $secondProjectId AND NEW.project_id_value = 'SND-5'",
            'project_task.project_id_value',
        );

        try {
            $exception = $this->captureThrowable(
                fn() => $this->taskService->addProject($owner->getId(), $task['id'], $secondProjectId),
            );
            self::assertInstanceOf(ProjectTaskConflictException::class, $exception);
            self::assertSame(HttpStatus::CONFLICT, $exception->getStatus());
            self::assertStringContainsString('Project ID', $exception->getMessage());
            self::assertStringNotContainsString('Task already belongs to the project.', $exception->getMessage());
        } finally {
            $this->dropTrigger($trigger);
        }

        self::assertCount(1, $this->taskService->getTask($owner->getId(), $task['id'])['projects']);
        self::assertSame(
            5,
            $this->projectEntityService->findOneById($secondProjectId)?->getNextTaskNumber(),
        );
    }

    public function testPerProjectProjectIdViolationAlsoReturnsProjectIdConflict(): void
    {
        $owner = $this->createUserFixture($this->uniqueLogin('per-project-id-race-owner'), 'Task Owner');
        $first = $this->createProjectFixture($owner->getId(), 'FRS');
        $second = $this->createProjectFixture($owner->getId(), 'SND', nextTaskNumber: 5);
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Existing task for per-project Project ID race',
            '',
            5,
            [$firstProjectId],
        );
        $trigger = $this->createUniqueTrigger(
            'project_task',
            "NEW.project_id = $secondProjectId AND NEW.project_id_value = 'SND-5'",
            'project_task.project_id, project_task.project_id_value',
        );

        try {
            $exception = $this->captureThrowable(
                fn() => $this->taskService->addProject($owner->getId(), $task['id'], $secondProjectId),
            );
            self::assertInstanceOf(ProjectTaskConflictException::class, $exception);
            self::assertStringContainsString('Project ID', $exception->getMessage());
            self::assertStringNotContainsString('Task already belongs to the project.', $exception->getMessage());
        } finally {
            $this->dropTrigger($trigger);
        }

        self::assertSame(
            5,
            $this->projectEntityService->findOneById($secondProjectId)?->getNextTaskNumber(),
        );
    }

    public function testNonUniquePersistenceFailureStillPropagates(): void
    {
        $owner = $this->createUserFixture($this->uniqueLogin('non-unique-owner'), 'Owner');
        $member = $this->createUserFixture($this->uniqueLogin('non-unique-member'), 'Member');
        $projectId = $this->createProjectFixture($owner->getId(), 'NUN')['project']->getId();
        $triggerName = 'non_unique_project_member_' . bin2hex(random_bytes(4));
        $this->pdo->exec(
            "CREATE TRIGGER $triggerName BEFORE INSERT ON project_member "
            . "WHEN NEW.project_id = $projectId AND NEW.user_id = {$member->getId()} "
            . "BEGIN SELECT RAISE(ABORT, 'FOREIGN KEY constraint failed'); END",
        );

        try {
            $exception = $this->captureThrowable(
                fn() => $this->projectService->addMember($owner->getId(), $projectId, $member->getId()),
            );
            self::assertInstanceOf(PersistenceException::class, $exception);
            self::assertStringContainsString('Failed to save new entity', $exception->getMessage());
        } finally {
            $this->dropTrigger($triggerName);
        }
    }

    private function createUniqueTrigger(
        string $table,
        string $when,
        string $constraint,
    ): string {
        $triggerName = 'unique_race_' . $table . '_' . bin2hex(random_bytes(4));
        $this->pdo->exec(
            "CREATE TRIGGER $triggerName BEFORE INSERT ON $table "
            . "WHEN $when "
            . "BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: $constraint'); END",
        );

        return $triggerName;
    }

    private function dropTrigger(string $triggerName): void
    {
        $this->pdo->exec("DROP TRIGGER IF EXISTS $triggerName");
    }

    private function captureThrowable(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $throwable) {
            return $throwable;
        }
        self::fail('Expected an exception.');
    }

    private function uniqueLogin(string $prefix): string
    {
        return $prefix . '-' . bin2hex(random_bytes(4));
    }
}

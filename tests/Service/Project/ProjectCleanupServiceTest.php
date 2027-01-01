<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use PDO;
use PDOException;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Persistence\TaskFieldValueEntity;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\DB\ProjectMemberEntityService;
use SmolCms\Service\DB\ProjectStateEntityService;
use SmolCms\Service\DB\ProjectTaskEntityService;
use SmolCms\Service\DB\ProjectTaskFieldEntityService;
use SmolCms\Service\DB\TaskCommentEntityService;
use SmolCms\Service\DB\TaskDependencyEntityService;
use SmolCms\Service\DB\TaskEntityService;
use SmolCms\Service\DB\TaskFieldValueEntityService;
use SmolCms\Service\Project\ProjectCleanupService;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\UserFixtureTrait;

class ProjectCleanupServiceTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    #[Autowire]
    private ProjectCleanupService $cleanupService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private ProjectEntityService $projectEntityService;

    #[Autowire]
    private ProjectMemberEntityService $projectMemberEntityService;

    #[Autowire]
    private ProjectStateEntityService $projectStateEntityService;

    #[Autowire]
    private ProjectTaskEntityService $projectTaskEntityService;

    #[Autowire]
    private ProjectTaskFieldEntityService $projectTaskFieldEntityService;

    #[Autowire]
    private TaskEntityService $taskEntityService;

    #[Autowire]
    private TaskCommentEntityService $taskCommentEntityService;

    #[Autowire]
    private TaskDependencyEntityService $taskDependencyEntityService;

    #[Autowire]
    private TaskFieldValueEntityService $taskFieldValueEntityService;

    #[Autowire]
    private ProjectService $projectService;

    #[Autowire]
    private TaskService $taskService;

    #[Autowire]
    private TaskCommentService $taskCommentService;

    public function testDeleteWholeProjectsRemovesDependentUnitsAndPreservesOtherProjects(): void
    {
        $owner = $this->createUserFixture('cleanup-owner', 'Cleanup Owner');
        $member = $this->createUserFixture('cleanup-member', 'Cleanup Member');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $memberId = IdTestUtils::requireId($member->getId());

        [$firstProjectId, $firstTaskId] = $this->createProjectWithTask($ownerId, 'DEL', 'First target');
        [$secondProjectId, $secondTaskId] = $this->createProjectWithTask($ownerId, 'DEL2', 'Second target');
        [$preservedProjectId, $preservedTaskId] = $this->createProjectWithTask($ownerId, 'KEEP', 'Preserved task');

        $firstField = $this->projectService->createField(
            $ownerId,
            $firstProjectId,
            'Target field',
            ProjectFieldType::TEXT,
            null,
            false,
        )[0];
        $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
            id: null,
            taskId: $firstTaskId,
            fieldId: $firstField['id'],
            value: 'target value',
        ));
        $preservedField = $this->projectService->createField(
            $ownerId,
            $preservedProjectId,
            'Preserved field',
            ProjectFieldType::TEXT,
            null,
            false,
        )[0];
        $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
            id: null,
            taskId: $preservedTaskId,
            fieldId: $preservedField['id'],
            value: 'preserved value',
        ));

        $targetComment = $this->taskCommentService->createComment(
            $ownerId,
            $firstTaskId,
            'Target decision',
            ['type' => 'options', 'options' => [['label' => 'Yes', 'text' => 'yes']]],
        );
        self::assertNotNull($targetComment);
        $this->taskCommentService->createComment($ownerId, $preservedTaskId, 'Preserved comment');
        $this->taskService->addDependency($ownerId, $preservedTaskId, $firstTaskId);
        $this->projectService->addMember($ownerId, $firstProjectId, $memberId);
        $this->projectService->addMember($ownerId, $preservedProjectId, $memberId);

        $result = $this->cleanupService->deleteWholeProjects([$firstProjectId, $secondProjectId]);

        self::assertSame(['projects' => 2, 'tasks' => 2, 'memberships' => 2], $result);
        self::assertNull($this->projectEntityService->findOneById($firstProjectId));
        self::assertNull($this->projectEntityService->findOneById($secondProjectId));
        self::assertNotNull($this->projectEntityService->findOneById($preservedProjectId));
        self::assertNull($this->taskEntityService->findOneById($firstTaskId));
        self::assertNull($this->taskEntityService->findOneById($secondTaskId));
        self::assertNotNull($this->taskEntityService->findOneById($preservedTaskId));
        self::assertSame([], $this->projectStateEntityService->findForProject($firstProjectId));
        self::assertSame([], $this->projectTaskFieldEntityService->findForProject($firstProjectId));
        self::assertSame([], $this->projectMemberEntityService->findForProject($firstProjectId));
        self::assertSame([], $this->projectTaskEntityService->findForProject($firstProjectId));
        self::assertSame([], $this->taskCommentEntityService->findForTask($firstTaskId));
        self::assertNull($this->taskCommentEntityService->findDecisionForComment($targetComment['id']));
        self::assertSame([], $this->taskFieldValueEntityService->findForTask($firstTaskId));
        self::assertSame([], $this->taskDependencyEntityService->findForTask($preservedTaskId));
        self::assertSame([], $this->taskDependencyEntityService->findDependentsOf($firstTaskId));

        self::assertCount(1, $this->projectMemberEntityService->findForProject($preservedProjectId));
        self::assertCount(1, $this->projectTaskEntityService->findForProject($preservedProjectId));
        self::assertCount(1, $this->taskCommentEntityService->findForTask($preservedTaskId));
        self::assertCount(1, $this->taskFieldValueEntityService->findForTask($preservedTaskId));
        self::assertNotNull($this->projectTaskFieldEntityService->findOneForProject(
            $preservedProjectId,
            $preservedField['id'],
        ));
    }

    public function testSharedTaskAbortsWithoutDeletingMembershipOrProject(): void
    {
        $owner = $this->createUserFixture('cleanup-shared-owner', 'Cleanup Owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        [$targetProjectId] = $this->createProjectWithTask($ownerId, 'SHR', 'Shared target');
        $preserved = $this->createProjectFixture($ownerId, 'OUT');
        $preservedProjectId = IdTestUtils::requireId($preserved['project']->getId());
        $taskId = $this->projectTaskEntityService->findForProject($targetProjectId)[0]->getTaskId();
        $this->taskService->addProject($ownerId, $taskId, $preservedProjectId);

        try {
            $this->cleanupService->deleteWholeProjects([$targetProjectId]);
            self::fail('A shared task must stop whole-unit cleanup.');
        } catch (InvalidStateException $exception) {
            self::assertStringContainsString('outside the cleanup set', $exception->getMessage());
        }

        self::assertNotNull($this->projectEntityService->findOneById($targetProjectId));
        self::assertNotNull($this->projectEntityService->findOneById($preservedProjectId));
        self::assertNotNull($this->taskEntityService->findOneById($taskId));
        self::assertCount(2, $this->projectTaskEntityService->findForTask($taskId));
    }

    public function testDatabaseFailureRollsBackTheWholeCleanupTransaction(): void
    {
        $owner = $this->createUserFixture('cleanup-rollback-owner', 'Cleanup Owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        [$projectId, $taskId] = $this->createProjectWithTask($ownerId, 'RBK', 'Rollback target');
        $this->taskCommentService->createComment($ownerId, $taskId, 'Rollback comment');
        $this->pdo->exec(
            "CREATE TRIGGER cleanup_project_fault BEFORE DELETE ON project "
            . "WHEN OLD.id = $projectId BEGIN SELECT RAISE(ABORT, 'cleanup fault'); END"
        );

        try {
            $this->cleanupService->deleteWholeProjects([$projectId]);
            self::fail('The injected database failure must abort cleanup.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('cleanup fault', $exception->getMessage());
        } finally {
            $this->pdo->exec('DROP TRIGGER cleanup_project_fault');
        }

        self::assertNotNull($this->projectEntityService->findOneById($projectId));
        self::assertNotNull($this->taskEntityService->findOneById($taskId));
        self::assertCount(1, $this->projectTaskEntityService->findForProject($projectId));
        self::assertCount(1, $this->taskCommentEntityService->findForTask($taskId));
    }

    public function testMissingProjectAbortsWithoutChangingExistingUnits(): void
    {
        $owner = $this->createUserFixture('cleanup-missing-owner', 'Cleanup Owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        [$projectId, $taskId] = $this->createProjectWithTask($ownerId, 'MIS', 'Missing project test');

        try {
            $this->cleanupService->deleteWholeProjects([$projectId, 999_999]);
            self::fail('A missing project must stop cleanup.');
        } catch (InvalidStateException $exception) {
            self::assertStringContainsString('does not exist', $exception->getMessage());
        }

        self::assertNotNull($this->projectEntityService->findOneById($projectId));
        self::assertNotNull($this->taskEntityService->findOneById($taskId));
        self::assertCount(1, $this->projectTaskEntityService->findForProject($projectId));
    }

    public function testMissingTaskAbortsWithoutChangingExistingUnits(): void
    {
        $owner = $this->createUserFixture('cleanup-orphan-owner', 'Cleanup Owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        [$projectId, $taskId] = $this->createProjectWithTask($ownerId, 'MST', 'Missing task target');
        $this->withForeignKeysDisabled(fn() => $this->taskEntityService->deleteById($taskId));

        try {
            $this->cleanupService->deleteWholeProjects([$projectId]);
            self::fail('A missing task must stop cleanup.');
        } catch (InvalidStateException $exception) {
            self::assertSame("Task $taskId is missing; no rows were changed.", $exception->getMessage());
        }

        self::assertNotNull($this->projectEntityService->findOneById($projectId));
        self::assertCount(1, $this->projectTaskEntityService->findForProject($projectId));
    }

    public function testMembershipStateFromAnotherProjectAbortsWithoutChangingExistingUnits(): void
    {
        $owner = $this->createUserFixture('cleanup-state-owner', 'Cleanup Owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        [$projectId, $taskId] = $this->createProjectWithTask($ownerId, 'STA', 'Invalid state target');
        $otherProject = $this->createProjectFixture($ownerId, 'OTH');
        $foreignStateId = IdTestUtils::requireId($otherProject['states']['TODO']->getId());
        $membership = $this->projectTaskEntityService->findForProject($projectId)[0];
        $membership->setStateId($foreignStateId);
        $this->projectTaskEntityService->update($membership);

        try {
            $this->cleanupService->deleteWholeProjects([$projectId]);
            self::fail('A membership state outside its project must stop cleanup.');
        } catch (InvalidStateException $exception) {
            self::assertSame(
                "Task $taskId has an invalid state in project $projectId; no rows were changed.",
                $exception->getMessage(),
            );
        }

        self::assertNotNull($this->projectEntityService->findOneById($projectId));
        self::assertNotNull($this->taskEntityService->findOneById($taskId));
        self::assertCount(1, $this->projectTaskEntityService->findForProject($projectId));
    }

    public function testMembershipValidationReportsFirstFailureInMembershipOrder(): void
    {
        $owner = $this->createUserFixture('cleanup-order-owner', 'Cleanup Owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        [$invalidStateProjectId, $invalidStateTaskId] = $this->createProjectWithTask($ownerId, 'ORD', 'First');
        [$missingTaskProjectId, $missingTaskId] = $this->createProjectWithTask($ownerId, 'ORD2', 'Second');
        $otherProject = $this->createProjectFixture($ownerId, 'REF');
        $foreignStateId = IdTestUtils::requireId($otherProject['states']['TODO']->getId());
        $membership = $this->projectTaskEntityService->findForProject($invalidStateProjectId)[0];
        $membership->setStateId($foreignStateId);
        $this->projectTaskEntityService->update($membership);
        $this->withForeignKeysDisabled(fn() => $this->taskEntityService->deleteById($missingTaskId));

        try {
            $this->cleanupService->deleteWholeProjects([$invalidStateProjectId, $missingTaskProjectId]);
            self::fail('Validation must stop at the first failing membership.');
        } catch (InvalidStateException $exception) {
            self::assertSame(
                "Task $invalidStateTaskId has an invalid state in project $invalidStateProjectId; no rows were changed.",
                $exception->getMessage(),
            );
        }

        self::assertNotNull($this->projectEntityService->findOneById($invalidStateProjectId));
        self::assertNotNull($this->projectEntityService->findOneById($missingTaskProjectId));
    }

    /** @return array{0: int, 1: int} */
    private function createProjectWithTask(int $ownerId, string $taskShort, string $title): array
    {
        $fixture = $this->createProjectFixture($ownerId, $taskShort);
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $task = $this->taskService->createTask($ownerId, $title, '', 5, [$projectId]);

        return [$projectId, IdTestUtils::requireId($task['id'])];
    }
}

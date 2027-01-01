<?php
declare(strict_types=1);

namespace SmolCms\Service\Project;

use PDO;
use SmolCms\Data\Persistence\ProjectEntity;
use SmolCms\Data\Persistence\ProjectMemberEntity;
use SmolCms\Data\Persistence\ProjectStateEntity;
use SmolCms\Data\Persistence\ProjectTaskEntity;
use SmolCms\Data\Persistence\ProjectTaskFieldEntity;
use SmolCms\Data\Persistence\TaskCommentDecisionEntity;
use SmolCms\Data\Persistence\TaskCommentDecisionOptionEntity;
use SmolCms\Data\Persistence\TaskCommentEntity;
use SmolCms\Data\Persistence\TaskDependencyEntity;
use SmolCms\Data\Persistence\TaskEntity;
use SmolCms\Data\Persistence\TaskFieldValueEntity;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\DB\ProjectStateEntityService;
use SmolCms\Service\DB\ProjectTaskEntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\QueryCriteria;
use SmolCms\Service\DB\TaskEntityService;

/**
 * Deletes complete project units for an explicitly authorized operator cleanup.
 * A task shared with a project outside the requested set is a safety stop:
 * removing only its membership would alter an unrelated project unit.
 */
readonly class ProjectCleanupService extends EntityService
{
    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private ProjectEntityService $projectEntityService,
        private ProjectTaskEntityService $projectTaskEntityService,
        private ProjectStateEntityService $projectStateEntityService,
        private TaskEntityService $taskEntityService,
    ) {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /**
     * @param list<int> $projectIds
     * @return array{projects: int, tasks: int, memberships: int}
     */
    public function deleteWholeProjects(array $projectIds): array
    {
        $projectIds = $this->normalizeProjectIds($projectIds);

        return $this->withinTransaction(function () use ($projectIds): array {
            $this->assertProjectsExist($projectIds);

            $memberships = $this->projectTaskEntityService->findForProjects($projectIds);
            $taskIds = $this->validateMemberships($memberships);
            $this->assertNoExternalTaskMemberships($taskIds, $projectIds);

            $this->deleteTaskScopedRows($taskIds);
            $this->deleteProjectScopedRows($projectIds, $taskIds);
            $this->assertCleanupCompleted($projectIds, $taskIds);

            return [
                'projects' => count($projectIds),
                'tasks' => count($taskIds),
                'memberships' => count($memberships),
            ];
        });
    }

    /**
     * @param list<int> $projectIds
     * @return list<int>
     */
    private function normalizeProjectIds(array $projectIds): array
    {
        $projectIds = $projectIds |> array_unique(...) |> array_values(...);
        if ($projectIds === []) {
            throw new InvalidStateException('At least one project ID is required for whole-unit cleanup.');
        }
        foreach ($projectIds as $projectId) {
            if ($projectId < 1) {
                throw new InvalidStateException('Project IDs must be positive integers.');
            }
        }
        return $projectIds;
    }

    /** @param list<int> $projectIds */
    private function assertProjectsExist(array $projectIds): void
    {
        $projects = $this->projectEntityService->findByIds($projectIds);
        if (count($projects) !== count($projectIds)) {
            throw new InvalidStateException('A requested project does not exist; no rows were changed.');
        }
    }

    /**
     * @param list<ProjectTaskEntity> $memberships
     * @return list<int>
     */
    private function validateMemberships(array $memberships): array
    {
        $taskIdMap = [];
        $stateIds = [];
        foreach ($memberships as $membership) {
            $taskIdMap[$membership->getTaskId()] = true;
            $stateIds[$membership->getStateId()] = true;
        }

        $tasks = $this->taskEntityService->findByIds(array_keys($taskIdMap));
        $states = $this->projectStateEntityService->findByIds(array_keys($stateIds));

        foreach ($memberships as $membership) {
            $taskId = $membership->getTaskId();
            if (!isset($tasks[$taskId])) {
                throw new InvalidStateException("Task $taskId is missing; no rows were changed.");
            }
            $state = $states[$membership->getStateId()] ?? null;
            if ($state === null || $state->getProjectId() !== $membership->getProjectId()) {
                throw new InvalidStateException(
                    "Task $taskId has an invalid state in project {$membership->getProjectId()}; no rows were changed.",
                );
            }
        }

        return array_keys($taskIdMap);
    }

    /**
     * @param list<int> $taskIds
     * @param list<int> $projectIds
     */
    private function assertNoExternalTaskMemberships(array $taskIds, array $projectIds): void
    {
        if ($taskIds === []) {
            return;
        }
        $allowedProjects = array_fill_keys($projectIds, true);
        foreach ($this->projectTaskEntityService->findForTaskIds($taskIds) as $membership) {
            if (!isset($allowedProjects[$membership->getProjectId()])) {
                throw new InvalidStateException(
                    "Task {$membership->getTaskId()} also belongs to project {$membership->getProjectId()} "
                    . 'outside the cleanup set; no rows were changed.',
                );
            }
        }
    }

    /** @param list<int> $taskIds */
    private function deleteTaskScopedRows(array $taskIds): void
    {
        if ($taskIds === []) {
            return;
        }
        $this->deleteDecisionRowsForTasks($taskIds);
        $this->deleteWhereIn(TaskCommentEntity::class, 'task_id', $taskIds);
        $this->deleteWhereIn(TaskDependencyEntity::class, 'task_id', $taskIds);
        $this->deleteWhereIn(TaskDependencyEntity::class, 'depends_on_task_id', $taskIds);
        $this->deleteWhereIn(TaskFieldValueEntity::class, 'task_id', $taskIds);
    }

    /**
     * @param list<int> $projectIds
     * @param list<int> $taskIds
     */
    private function deleteProjectScopedRows(array $projectIds, array $taskIds): void
    {
        $this->deleteFieldValuesForProjects($projectIds);
        $this->deleteWhereIn(ProjectTaskEntity::class, 'project_id', $projectIds);
        $this->deleteWhereIn(ProjectTaskEntity::class, 'task_id', $taskIds);
        $this->deleteWhereIn(ProjectTaskFieldEntity::class, 'project_id', $projectIds);
        $this->deleteWhereIn(ProjectStateEntity::class, 'project_id', $projectIds);
        $this->deleteWhereIn(ProjectMemberEntity::class, 'project_id', $projectIds);
        $this->deleteWhereIn(TaskEntity::class, 'id', $taskIds);
        $this->deleteWhereIn(ProjectEntity::class, 'id', $projectIds);
    }

    /**
     * @param list<int> $projectIds
     * @param list<int> $taskIds
     */
    private function assertCleanupCompleted(array $projectIds, array $taskIds): void
    {
        if ($this->projectTaskEntityService->findForProjects($projectIds) !== []) {
            throw new InvalidStateException('Project memberships remain after cleanup; rolling back.');
        }
        $this->assertNoRemainingEntities(
            'Project',
            $this->projectEntityService->findByIds($projectIds),
            $projectIds,
        );
        $this->assertNoRemainingEntities(
            'Task',
            $this->taskEntityService->findByIds($taskIds),
            $taskIds,
        );
    }

    /**
     * @param array<int, object> $remainingEntities Keyed by entity ID.
     * @param list<int> $ids
     */
    private function assertNoRemainingEntities(string $label, array $remainingEntities, array $ids): void
    {
        foreach ($ids as $id) {
            if (isset($remainingEntities[$id])) {
                throw new InvalidStateException("$label $id remains after cleanup; rolling back.");
            }
        }
    }

    /** @param list<int> $taskIds */
    private function deleteDecisionRowsForTasks(array $taskIds): void
    {
        foreach ($this->chunkInValues($taskIds) as $taskChunk) {
            $optionCriteria = new QueryCriteria();
            $optionPlaceholders = $optionCriteria->addInListParameters('cleanup_task', $taskChunk);
            $optionCriteria->delete(TaskCommentDecisionOptionEntity::class)
                ->andWhereRaw(
                    'decision_id IN (SELECT id FROM task_comment_decision WHERE comment_id IN '
                    . '(SELECT id FROM task_comment WHERE task_id IN (' . $optionPlaceholders . ')))'
                );
            $this->execute($optionCriteria);

            $decisionCriteria = new QueryCriteria();
            $decisionPlaceholders = $decisionCriteria->addInListParameters('cleanup_task', $taskChunk);
            $decisionCriteria->delete(TaskCommentDecisionEntity::class)
                ->andWhereRaw(
                    'comment_id IN (SELECT id FROM task_comment WHERE task_id IN ('
                    . $decisionPlaceholders . '))'
                );
            $this->execute($decisionCriteria);
        }
    }

    /** @param list<int> $projectIds */
    private function deleteFieldValuesForProjects(array $projectIds): void
    {
        foreach ($this->chunkInValues($projectIds) as $projectChunk) {
            $criteria = new QueryCriteria();
            $placeholders = $criteria->addInListParameters('cleanup_project', $projectChunk);
            $criteria->delete(TaskFieldValueEntity::class)
                ->andWhereRaw(
                    'field_id IN (SELECT id FROM project_task_field WHERE project_id IN ('
                    . $placeholders . '))'
                );
            $this->execute($criteria);
        }
    }

    /**
     * @param class-string $entityClass
     * @param list<int> $values
     */
    private function deleteWhereIn(string $entityClass, string $column, array $values): void
    {
        foreach ($this->chunkInValues($values) as $chunk) {
            $criteria = new QueryCriteria();
            $criteria->delete($entityClass)
                ->andWhereIn($column, $chunk, 'cleanup_' . $column);
            $this->execute($criteria);
        }
    }
}

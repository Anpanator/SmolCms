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
        $projectIds = $projectIds |> array_unique(...) |> array_values(...);
        if ($projectIds === []) {
            throw new InvalidStateException('At least one project ID is required for whole-unit cleanup.');
        }
        foreach ($projectIds as $projectId) {
            if ($projectId < 1) {
                throw new InvalidStateException('Project IDs must be positive integers.');
            }
        }

        return $this->withinTransaction(function () use ($projectIds): array {
            $projects = $this->projectEntityService->findByIds($projectIds);
            if (count($projects) !== count($projectIds)) {
                throw new InvalidStateException('A requested project does not exist; no rows were changed.');
            }

            $memberships = $this->projectTaskEntityService->findForProjects($projectIds);
            $taskIdMap = [];
            foreach ($memberships as $membership) {
                $taskId = $membership->getTaskId();
                $taskIdMap[$taskId] = true;
                if ($this->taskEntityService->findOneById($taskId) === null) {
                    throw new InvalidStateException("Task $taskId is missing; no rows were changed.");
                }
                if ($this->projectStateEntityService->findOneForProject(
                    $membership->getProjectId(),
                    $membership->getStateId(),
                ) === null) {
                    throw new InvalidStateException(
                        "Task $taskId has an invalid state in project {$membership->getProjectId()}; no rows were changed.",
                    );
                }
            }
            $taskIds = array_keys($taskIdMap);

            if ($taskIds !== []) {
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

            if ($taskIds !== []) {
                $this->deleteDecisionRowsForTasks($taskIds);
                $this->deleteWhereIn(TaskCommentEntity::class, 'task_id', $taskIds);
                $this->deleteWhereIn(TaskDependencyEntity::class, 'task_id', $taskIds);
                $this->deleteWhereIn(TaskDependencyEntity::class, 'depends_on_task_id', $taskIds);
                $this->deleteWhereIn(TaskFieldValueEntity::class, 'task_id', $taskIds);
            }
            $this->deleteFieldValuesForProjects($projectIds);
            $this->deleteWhereIn(ProjectTaskEntity::class, 'project_id', $projectIds);
            $this->deleteWhereIn(ProjectTaskEntity::class, 'task_id', $taskIds);
            $this->deleteWhereIn(ProjectTaskFieldEntity::class, 'project_id', $projectIds);
            $this->deleteWhereIn(ProjectStateEntity::class, 'project_id', $projectIds);
            $this->deleteWhereIn(ProjectMemberEntity::class, 'project_id', $projectIds);
            $this->deleteWhereIn(TaskEntity::class, 'id', $taskIds);
            $this->deleteWhereIn(ProjectEntity::class, 'id', $projectIds);

            if ($this->projectTaskEntityService->findForProjects($projectIds) !== []) {
                throw new InvalidStateException('Project memberships remain after cleanup; rolling back.');
            }
            foreach ($projectIds as $projectId) {
                if ($this->projectEntityService->findOneById($projectId) !== null) {
                    throw new InvalidStateException("Project $projectId remains after cleanup; rolling back.");
                }
            }
            foreach ($taskIds as $taskId) {
                if ($this->taskEntityService->findOneById($taskId) !== null) {
                    throw new InvalidStateException("Task $taskId remains after cleanup; rolling back.");
                }
            }

            return [
                'projects' => count($projectIds),
                'tasks' => count($taskIds),
                'memberships' => count($memberships),
            ];
        });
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

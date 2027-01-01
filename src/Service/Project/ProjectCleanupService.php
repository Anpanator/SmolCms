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

            $taskParameters = [];
            $taskIdList = $this->buildIdList('cleanup_task', $taskIds, $taskParameters);
            $projectParameters = [];
            $projectIdList = $this->buildIdList('cleanup_project', $projectIds, $projectParameters);

            if ($taskIds !== []) {
                $this->deleteRaw(
                    TaskCommentDecisionOptionEntity::class,
                    'decision_id IN (SELECT id FROM task_comment_decision WHERE comment_id IN '
                    . '(SELECT id FROM task_comment WHERE task_id IN (' . $taskIdList . ')))',
                    $taskParameters,
                );
                $this->deleteRaw(
                    TaskCommentDecisionEntity::class,
                    'comment_id IN (SELECT id FROM task_comment WHERE task_id IN (' . $taskIdList . '))',
                    $taskParameters,
                );
                $this->deleteRaw(
                    TaskCommentEntity::class,
                    'task_id IN (' . $taskIdList . ')',
                    $taskParameters,
                );
                $this->deleteRaw(
                    TaskDependencyEntity::class,
                    'task_id IN (' . $taskIdList . ') OR depends_on_task_id IN (' . $taskIdList . ')',
                    $taskParameters,
                );
            }

            $fieldValueCondition = 'field_id IN (SELECT id FROM project_task_field '
                . 'WHERE project_id IN (' . $projectIdList . '))';
            $fieldValueParameters = $projectParameters;
            $membershipCondition = 'project_id IN (' . $projectIdList . ')';
            $membershipParameters = $projectParameters;
            if ($taskIds !== []) {
                $fieldValueCondition = 'task_id IN (' . $taskIdList . ') OR ' . $fieldValueCondition;
                $fieldValueParameters = array_merge($taskParameters, $projectParameters);
                $membershipCondition = $membershipCondition . ' OR task_id IN (' . $taskIdList . ')';
                $membershipParameters = array_merge($taskParameters, $projectParameters);
            }
            $this->deleteRaw(TaskFieldValueEntity::class, $fieldValueCondition, $fieldValueParameters);
            $this->deleteRaw(ProjectTaskEntity::class, $membershipCondition, $membershipParameters);
            $this->deleteRaw(
                ProjectTaskFieldEntity::class,
                'project_id IN (' . $projectIdList . ')',
                $projectParameters,
            );
            $this->deleteRaw(
                ProjectStateEntity::class,
                'project_id IN (' . $projectIdList . ')',
                $projectParameters,
            );
            $this->deleteRaw(
                ProjectMemberEntity::class,
                'project_id IN (' . $projectIdList . ')',
                $projectParameters,
            );
            if ($taskIds !== []) {
                $this->deleteRaw(TaskEntity::class, 'id IN (' . $taskIdList . ')', $taskParameters);
            }
            $this->deleteRaw(ProjectEntity::class, 'id IN (' . $projectIdList . ')', $projectParameters);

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

    /** @param list<int> $ids @param array<string, int> $parameters */
    private function buildIdList(string $prefix, array $ids, array &$parameters): string
    {
        $placeholders = [];
        foreach (array_values($ids) as $index => $id) {
            $name = $prefix . '_' . $index;
            $parameters[$name] = $id;
            $placeholders[] = ':' . $name;
        }
        return implode(', ', $placeholders);
    }

    /** @param class-string $entityClass @param array<string, int> $parameters */
    private function deleteRaw(string $entityClass, string $condition, array $parameters): void
    {
        $criteria = new QueryCriteria();
        $criteria->delete($entityClass)
            ->andWhereRaw($condition)
            ->withParameters($parameters);
        $this->execute($criteria);
    }
}

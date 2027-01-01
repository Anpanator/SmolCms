<?php

declare(strict_types=1);

namespace SmolCms\Service\Project;

use DateTime;
use PDO;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Persistence\ProjectEntity;
use SmolCms\Data\Persistence\ProjectStateEntity;
use SmolCms\Data\Persistence\ProjectTaskEntity;
use SmolCms\Data\Persistence\ProjectTaskFieldEntity;
use SmolCms\Data\Persistence\TaskDependencyEntity;
use SmolCms\Data\Persistence\TaskEntity;
use SmolCms\Data\Persistence\TaskFieldValueEntity;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Exception\PersistenceException;
use SmolCms\Exception\ProjectTaskConflictException;
use SmolCms\Exception\ProjectTaskNotFoundException;
use SmolCms\Exception\ProjectTaskValidationException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\DB\ProjectStateEntityService;
use SmolCms\Service\DB\ProjectTaskEntityService;
use SmolCms\Service\DB\ProjectTaskFieldEntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\SqlHelper;
use SmolCms\Service\DB\TaskCommentEntityService;
use SmolCms\Service\DB\TaskDependencyEntityService;
use SmolCms\Service\DB\TaskEntityService;
use SmolCms\Service\DB\TaskFieldValueEntityService;
use SmolCms\Service\Validation\CalendarDate;
use Throwable;

/**
 * Task-domain rules: multi-project membership, per-project Project IDs and
 * states, dependencies with a WIP gate, inherited dynamic fields, and search.
 *
 * All visibility decisions use ProjectAccessService: a task is visible when at
 * least one of its memberships points at an owned or assigned project.
 */
readonly class TaskService extends EntityService
{
    public const int SUGGEST_QUERY_MIN_LENGTH = 3;
    public const int SUGGEST_QUERY_MAX_LENGTH = 255;
    public const int SUGGEST_QUERY_LIMIT = 5;

    private const int MAX_TITLE_LENGTH = 255;
    private const int MAX_DESCRIPTION_LENGTH = 10000;
    private const int DEFAULT_PER_PAGE = 25;
    private const int MAX_PER_PAGE = 100;
    private const int MAX_PAGE = 1_000_000_000;
    private const string PROJECT_ID_PATTERN = '/^([A-Z][A-Z0-9]{0,9})-([1-9][0-9]*)$/Di';

    public function __construct(
        PDO                              $pdo,
        CaseConverter                    $caseConverter,
        QueryBuilder                     $queryBuilder,
        EntityAttributeProcessor         $entityAttributeProcessor,
        private ProjectAccessService     $projectAccessService,
        private ProjectEntityService     $projectEntityService,
        private ProjectStateEntityService $projectStateEntityService,
        private ProjectTaskEntityService $projectTaskEntityService,
        private ProjectTaskFieldEntityService $projectTaskFieldEntityService,
        private TaskEntityService        $taskEntityService,
        private TaskCommentEntityService $taskCommentEntityService,
        private TaskDependencyEntityService $taskDependencyEntityService,
        private TaskFieldValueEntityService $taskFieldValueEntityService,
        private ProjectTaskFieldFilterService $projectTaskFieldFilterService,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /**
     * Creating a task directly in WIP or a later state in any of its projects
     * applies the same dependency gate as updateState().
     *
     * @param list<int|string> $projectIds
     * @param list<int|string> $dependencyIds
     * @param array<int|string, mixed> $fieldValues
     * @param array<int|string, int|string|null> $initialStates Project ID => state ID.
     * @return array<string, mixed> Task detail.
     */
    public function createTask(
        int    $actorId,
        string $title,
        string $description,
        int    $priority,
        array  $projectIds,
        array  $dependencyIds = [],
        array  $fieldValues = [],
        array  $initialStates = [],
    ): array
    {
        $title = $this->normalizeTitle($title);
        $this->validateDescription($description);
        $this->validatePriority($priority);

        $projectIds = $this->normalizeProjectIds($projectIds);
        if ($projectIds === []) {
            throw new ProjectTaskValidationException('At least one project is required.');
        }

        $visibleProjects = $this->visibleProjectMap($actorId);
        foreach ($projectIds as $projectId) {
            if (!isset($visibleProjects[$projectId])) {
                throw new ProjectTaskNotFoundException('Project not found.');
            }
        }

        $initialStates = $this->normalizeInitialStates($initialStates, $projectIds);
        $dependencyIds = $this->normalizeTaskIdentifiers($actorId, $dependencyIds, 'dependencyIds');
        foreach ($dependencyIds as $dependencyId) {
            $this->requireVisibleTask($dependencyId, $visibleProjects);
        }

        $taskId = $this->withinTransaction(function () use (
            $title,
            $description,
            $priority,
            $projectIds,
            $dependencyIds,
            $fieldValues,
            $initialStates,
        ): int {
            foreach ($projectIds as $projectId) {
                $initialState = $this->resolveState($projectId, $initialStates[$projectId] ?? null);
                $wipState = $this->projectStateEntityService->findOneByKind(
                    $projectId,
                    ProjectStateKind::WIP,
                );
                if ($wipState === null) {
                    throw new InvalidStateException('Project has no WIP state.');
                }
                if ($initialState->getPosition() >= $wipState->getPosition()) {
                    $states = $this->loadStatesForProjects([$projectId])[$projectId] ?? [];
                    $this->assertDependenciesDoneInProject($projectId, $dependencyIds, $states);
                }
            }

            $now = new DateTime();
            $task = new TaskEntity(
                id: null,
                title: $title,
                description: $description,
                priority: $priority,
                created: $now,
                updated: $now,
                revision: 1,
            );
            $this->taskEntityService->saveAsNew($task);
            $taskId = $this->requireTaskId($task);

            foreach ($projectIds as $projectId) {
                $this->createMembership(
                    $projectId,
                    $taskId,
                    $initialStates[$projectId] ?? null,
                );
            }
            foreach ($dependencyIds as $dependencyId) {
                $this->taskDependencyEntityService->saveAsNew(new TaskDependencyEntity(
                    id: null,
                    taskId: $taskId,
                    dependsOnTaskId: $dependencyId,
                    created: $now,
                ));
            }
            if ($fieldValues !== []) {
                $this->applyFieldValues($taskId, $this->fieldsForProjects($projectIds), $fieldValues);
            }

            return $taskId;
        });

        return $this->buildTaskDetailForActor($actorId, $taskId)
            ?? throw new InvalidStateException('Newly created task is not visible to its creator.');
    }

    /** @return array<string, mixed>|null Task detail. */
    public function getTask(int $actorId, int $taskId): ?array
    {
        if ($taskId <= 0) {
            return null;
        }
        $task = $this->taskEntityService->findOneById($taskId);
        if ($task === null) {
            return null;
        }
        $visibleProjects = $this->visibleProjectMap($actorId);
        if ($this->visibleMemberships($taskId, $visibleProjects) === []) {
            return null;
        }
        return $this->buildTaskDetail($task, $visibleProjects);
    }

    /** @return array<string, mixed>|null Task detail. */
    public function getTaskByProjectId(int $actorId, string $projectIdValue): ?array
    {
        $resolved = $this->resolveVisibleTaskByProjectId($actorId, $projectIdValue);
        if ($resolved === null) {
            return null;
        }
        [$task, $visibleProjects] = $resolved;
        return $this->buildTaskDetail($task, $visibleProjects);
    }

    /** @return int|null Visible task ID; null when malformed, missing, or invisible. */
    public function getTaskIdByProjectId(int $actorId, string $projectIdValue): ?int
    {
        $resolved = $this->resolveVisibleTaskByProjectId($actorId, $projectIdValue);
        return $resolved === null
            ? null
            : $this->requireTaskId($resolved[0]);
    }

    /**
     * Resolves a positive numeric task ID or a displayed Project ID to a task ID.
     * Numeric identifiers are returned for the caller's usual visibility check;
     * Project IDs require the requested membership to be visible to the actor.
     * Malformed, overflow, unknown, or invisible identifiers return null.
     */
    public function resolveTaskId(int $actorId, int|string $taskIdentifier): ?int
    {
        if (is_int($taskIdentifier)) {
            return $taskIdentifier > 0 ? $taskIdentifier : null;
        }
        $numericTaskId = self::parseNumericId($taskIdentifier);
        if ($numericTaskId !== null) {
            return $numericTaskId > 0 ? $numericTaskId : null;
        }
        return $this->getTaskIdByProjectId($actorId, $taskIdentifier);
    }

    /**
     * Applies a PATCH-managed content update. The task is re-read and its
     * revision compared inside the same immediate transaction as the writes,
     * so a stale save cannot overwrite newer content.
     *
     * A request without content fields and with null or empty fieldValues is a
     * no-op: it returns the current detail without writing or bumping the
     * revision. An empty fieldValues array never clears stored values; clearing
     * a field uses a null value for that field. Any supplied title, description,
     * or priority, or non-empty fieldValues, is written and bumps the revision
     * exactly once, even when the new value equals the stored one.
     *
     * @param array<int|string, mixed>|null $fieldValues
     * @return array<string, mixed>|null Task detail.
     */
    public function updateTask(
        int     $actorId,
        int     $taskId,
        int     $revision,
        ?string $title,
        ?string $description,
        ?int    $priority,
        ?array  $fieldValues,
    ): ?array
    {
        if ($taskId <= 0) {
            return null;
        }

        return $this->withinTransaction(function () use (
            $actorId,
            $taskId,
            $revision,
            $title,
            $description,
            $priority,
            $fieldValues,
        ): ?array {
            $task = $this->taskEntityService->findOneById($taskId);
            if ($task === null) {
                return null;
            }
            $visibleProjects = $this->visibleProjectMap($actorId);
            $memberships = $this->visibleMemberships($taskId, $visibleProjects);
            if ($memberships === []) {
                return null;
            }
            if ($task->getRevision() !== $revision) {
                throw new ProjectTaskConflictException(
                    'The task revision is stale; reload the task before saving.',
                );
            }

            $changed = false;
            if ($title !== null) {
                $task->setTitle($this->normalizeTitle($title));
                $changed = true;
            }
            if ($description !== null) {
                $this->validateDescription($description);
                $task->setDescription($description);
                $changed = true;
            }
            if ($priority !== null) {
                $this->validatePriority($priority);
                $task->setPriority($priority);
                $changed = true;
            }
            if ($fieldValues !== null && $fieldValues !== []) {
                $projectIds = array_map(
                    static fn(ProjectTaskEntity $membership): int => $membership->getProjectId(),
                    $memberships,
                );
                $this->applyFieldValues($taskId, $this->fieldsForProjects($projectIds), $fieldValues);
                $changed = true;
            }
            if ($changed) {
                $task->setRevision($task->getRevision() + 1);
                $task->setUpdated(new DateTime());
                $this->taskEntityService->update($task);
            }

            return $this->buildTaskDetail($task, $visibleProjects);
        });
    }

    public function deleteTask(int $actorId, int $taskId): bool
    {
        if ($taskId <= 0) {
            return false;
        }
        $task = $this->taskEntityService->findOneById($taskId);
        if ($task === null) {
            return false;
        }
        $visibleProjects = $this->visibleProjectMap($actorId);
        if ($this->visibleMemberships($taskId, $visibleProjects) === []) {
            return false;
        }

        $this->withinTransaction(function () use ($taskId): void {
            $this->taskCommentEntityService->deleteForTask($taskId);
            $this->taskDependencyEntityService->deleteForTask($taskId);
            $this->taskDependencyEntityService->deleteWhereDependsOn($taskId);
            $this->taskFieldValueEntityService->deleteForTask($taskId);
            $this->projectTaskEntityService->deleteForTask($taskId);
            $this->taskEntityService->deleteById($taskId);
        });
        return true;
    }

    /** @return array<string, mixed> Task detail. */
    public function addProject(int $actorId, int $taskId, int $projectId): array
    {
        if ($taskId <= 0 || $projectId <= 0) {
            throw new ProjectTaskNotFoundException('Task or project not found.');
        }
        $visibleProjects = $this->visibleProjectMap($actorId);
        $this->requireVisibleTask($taskId, $visibleProjects);
        $project = $visibleProjects[$projectId] ?? null;
        if ($project === null) {
            throw new ProjectTaskNotFoundException('Project not found.');
        }
        $this->withinTransaction(function () use ($projectId, $taskId): void {
            if ($this->projectTaskEntityService->findOne($projectId, $taskId) !== null) {
                throw new ProjectTaskConflictException('Task already belongs to the project.');
            }

            try {
                $this->createMembership($projectId, $taskId, null);
            } catch (PersistenceException $exception) {
                if (SqlHelper::isUniqueConstraintViolation($exception)) {
                    throw new ProjectTaskConflictException('Task already belongs to the project.');
                }
                throw $exception;
            }
        });

        return $this->buildTaskDetailForActor($actorId, $taskId)
            ?? throw new InvalidStateException('Task is unexpectedly invisible after adding a project.');
    }

    /** @return array<string, mixed> Task detail. */
    public function removeProject(int $actorId, int $taskId, int $projectId): array
    {
        if ($taskId <= 0 || $projectId <= 0) {
            throw new ProjectTaskNotFoundException('Task or project not found.');
        }
        $visibleProjects = $this->visibleProjectMap($actorId);
        $this->requireVisibleTask($taskId, $visibleProjects);
        if (!isset($visibleProjects[$projectId])) {
            throw new ProjectTaskNotFoundException('Project not found.');
        }
        $this->withinTransaction(function () use ($projectId, $taskId): void {
            if ($this->projectTaskEntityService->findOne($projectId, $taskId) === null) {
                throw new ProjectTaskNotFoundException('Task does not belong to the project.');
            }
            if ($this->projectTaskEntityService->countForTask($taskId) <= 1) {
                throw new ProjectTaskConflictException('A task must belong to at least one project.');
            }
            $this->projectTaskEntityService->deleteMembership($projectId, $taskId);
            // Field values deliberately remain attached to the task.
        });

        return $this->buildTaskDetailForActor($actorId, $taskId, allowEmptyProjects: true)
            ?? throw new InvalidStateException('Task disappeared after removing a project.');
    }

    /** @return array<string, mixed> Task detail. */
    public function addDependency(int $actorId, int $taskId, int $dependsOnTaskId): array
    {
        if ($taskId <= 0 || $dependsOnTaskId <= 0) {
            throw new ProjectTaskNotFoundException('Task not found.');
        }
        $visibleProjects = $this->visibleProjectMap($actorId);
        $this->requireVisibleTask($taskId, $visibleProjects);
        $this->requireVisibleTask($dependsOnTaskId, $visibleProjects);

        $this->withinTransaction(function () use ($taskId, $dependsOnTaskId): void {
            if ($taskId === $dependsOnTaskId) {
                throw new ProjectTaskConflictException('A task cannot depend on itself.');
            }
            if ($this->taskDependencyEntityService->findOne($taskId, $dependsOnTaskId) !== null) {
                throw new ProjectTaskConflictException('Dependency already exists.');
            }
            if ($this->wouldCreateCycle($taskId, $dependsOnTaskId)) {
                throw new ProjectTaskConflictException('Dependency would create a cycle.');
            }

            $this->taskDependencyEntityService->saveAsNew(new TaskDependencyEntity(
                id: null,
                taskId: $taskId,
                dependsOnTaskId: $dependsOnTaskId,
                created: new DateTime(),
            ));
        });

        return $this->buildTaskDetailForActor($actorId, $taskId)
            ?? throw new InvalidStateException('Task is unexpectedly invisible after adding a dependency.');
    }

    /** @return array<string, mixed> Task detail. */
    public function removeDependency(int $actorId, int $taskId, int $dependsOnTaskId): array
    {
        if ($taskId <= 0 || $dependsOnTaskId <= 0) {
            throw new ProjectTaskNotFoundException('Task not found.');
        }
        $visibleProjects = $this->visibleProjectMap($actorId);
        $this->requireVisibleTask($taskId, $visibleProjects);
        $this->requireVisibleTask($dependsOnTaskId, $visibleProjects);
        if (!$this->taskDependencyEntityService->delete($taskId, $dependsOnTaskId)) {
            throw new ProjectTaskNotFoundException('Dependency not found.');
        }

        return $this->buildTaskDetailForActor($actorId, $taskId)
            ?? throw new InvalidStateException('Task is unexpectedly invisible after removing a dependency.');
    }

    /**
     * Moves a task inside one project. Moving a task into or within WIP or a
     * later state requires every dependency to be Done in that same project.
     *
     * @return array<string, mixed>|null Task detail.
     */
    public function updateState(int $actorId, int $projectId, int $taskId, int $stateId): ?array
    {
        if ($projectId <= 0 || $taskId <= 0) {
            return null;
        }
        if ($stateId <= 0) {
            throw new ProjectTaskValidationException('State not found in project.');
        }
        $task = $this->taskEntityService->findOneById($taskId);
        if ($task === null) {
            return null;
        }
        $visibleProjects = $this->visibleProjectMap($actorId);
        if (!isset($visibleProjects[$projectId])) {
            return null;
        }
        $membership = $this->projectTaskEntityService->findOne($projectId, $taskId);
        if ($membership === null) {
            return null;
        }

        $this->withinTransaction(function () use ($projectId, $taskId, $stateId, $membership): void {
            $targetState = $this->projectStateEntityService->findOneForProject($projectId, $stateId);
            if ($targetState === null) {
                throw new ProjectTaskValidationException('State not found in project.');
            }
            $states = $this->loadStatesForProjects([$projectId])[$projectId] ?? [];
            $currentState = $states[$membership->getStateId()] ?? null;
            if ($currentState === null) {
                throw new InvalidStateException('Task membership references a missing state.');
            }
            $wipState = $this->projectStateEntityService->findOneByKind($projectId, ProjectStateKind::WIP);
            if ($wipState === null) {
                throw new InvalidStateException('Project has no WIP state.');
            }

            $this->assertDependenciesDoneForTransitionWithStates(
                $projectId,
                $taskId,
                $targetState,
                $states,
                $wipState,
            );

            if ($membership->getStateId() !== $stateId) {
                $membership->setStateId($stateId);
                $membership->setStateChangedAt(new DateTime());
                $this->projectTaskEntityService->update($membership);
            }
        });

        return $this->buildTaskDetailForActor($actorId, $taskId);
    }

    /**
     * Applies the ordinary transition dependency rule to a caller that already
     * authorized a project operation, such as bulk state removal.
     */
    public function assertDependenciesDoneForTransition(
        int              $projectId,
        int              $taskId,
        ProjectStateEntity $targetState,
    ): void {
        $states = $this->loadStatesForProjects([$projectId])[$projectId] ?? [];
        $wipState = $this->projectStateEntityService->findOneByKind($projectId, ProjectStateKind::WIP);
        if ($wipState === null) {
            throw new InvalidStateException('Project has no WIP state.');
        }
        $this->assertDependenciesDoneForTransitionWithStates(
            $projectId,
            $taskId,
            $targetState,
            $states,
            $wipState,
        );
    }

    /**
     * @param array{
     *     q?: mixed,
     *     projectId?: mixed,
     *     projectIdValue?: mixed,
     *     stateId?: mixed,
     *     state?: mixed,
     *     priorityMin?: mixed,
     *     priorityMax?: mixed,
     *     createdFrom?: mixed,
     *     createdTo?: mixed,
     *     fieldValues?: mixed,
     *     page?: mixed,
     *     perPage?: mixed,
     * } $filters
     * @return array{tasks: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function search(int $actorId, array $filters): array
    {
        $visibleProjects = $this->visibleProjectMap($actorId);
        $visibleProjectIds = array_keys($visibleProjects);

        $projectId = $this->optionalPositiveInt($filters['projectId'] ?? null, 'projectId');
        if ($projectId !== null && !isset($visibleProjects[$projectId])) {
            throw new ProjectTaskNotFoundException('Project not found.');
        }
        $projectIdValue = $this->optionalString($filters['projectIdValue'] ?? null);
        $stateId = $this->optionalPositiveInt($filters['stateId'] ?? null, 'stateId');
        $stateName = $this->optionalString($filters['state'] ?? null);
        $titleQuery = $this->optionalString($filters['q'] ?? null);
        $priorityMin = $this->optionalPriority($filters['priorityMin'] ?? null, 'priorityMin');
        $priorityMax = $this->optionalPriority($filters['priorityMax'] ?? null, 'priorityMax');
        if ($priorityMin !== null && $priorityMax !== null && $priorityMin > $priorityMax) {
            throw new ProjectTaskValidationException('priorityMin must not exceed priorityMax.');
        }
        $createdFrom = $this->normalizeDateFilter($filters['createdFrom'] ?? null, 'createdFrom');
        $createdTo = $this->normalizeDateFilter($filters['createdTo'] ?? null, 'createdTo', exclusive: true);
        $fieldFilters = $this->normalizeSearchFieldFilters($projectId, $filters['fieldValues'] ?? null);

        $page = $this->normalizePage($filters['page'] ?? null);
        $perPage = $this->normalizePerPage($filters['perPage'] ?? null);

        $result = $this->taskEntityService->search(
            $visibleProjectIds,
            $projectId,
            $projectIdValue,
            $stateId,
            $stateName,
            $titleQuery,
            $priorityMin,
            $priorityMax,
            $createdFrom,
            $createdTo,
            $fieldFilters,
            $perPage,
            ($page - 1) * $perPage,
        );

        return [
            'tasks' => array_values($this->buildTaskSummaries($result['tasks'], $visibleProjects)),
            'page' => $page,
            'perPage' => $perPage,
            'total' => $result['total'],
        ];
    }

    /**
     * Builds the deliberately narrow autocomplete projection. Matching and
     * visibility both use visible memberships; hidden memberships are never
     * used as a Project-ID match or included in the returned labels.
     *
     * @return array{tasks: list<array{
     *     id: int,
     *     title: string,
     *     projects: list<array{projectId: int, projectName: string, projectIdValue: string}>
     * }>}
     */
    public function suggest(int $actorId, string $query): array
    {
        $query = mb_trim($query);
        $length = mb_strlen($query);
        if ($length < self::SUGGEST_QUERY_MIN_LENGTH || $length > self::SUGGEST_QUERY_MAX_LENGTH) {
            throw new ProjectTaskValidationException(sprintf(
                'The task suggestion query must contain between %d and %d characters.',
                self::SUGGEST_QUERY_MIN_LENGTH,
                self::SUGGEST_QUERY_MAX_LENGTH,
            ));
        }

        $visibleProjects = $this->visibleProjectMap($actorId);
        $tasks = $this->taskEntityService->suggest(
            array_keys($visibleProjects),
            $query,
            self::SUGGEST_QUERY_LIMIT,
        );
        if ($tasks === []) {
            return ['tasks' => []];
        }

        $projectsByTask = [];
        $taskIds = array_map($this->requireTaskId(...), $tasks);
        foreach ($this->projectTaskEntityService->findForTaskIds($taskIds) as $membership) {
            $projectId = $membership->getProjectId();
            $project = $visibleProjects[$projectId] ?? null;
            if ($project === null) {
                continue;
            }
            $projectsByTask[$membership->getTaskId()][] = [
                'projectId' => $projectId,
                'projectName' => $project->getName(),
                'projectIdValue' => $membership->getProjectIdValue(),
            ];
        }
        foreach ($projectsByTask as &$projects) {
            usort($projects, static function (array $left, array $right): int {
                $nameComparison = strcmp(
                    SqlHelper::foldCase($left['projectName']),
                    SqlHelper::foldCase($right['projectName']),
                );
                return $nameComparison !== 0
                    ? $nameComparison
                    : $left['projectId'] <=> $right['projectId'];
            });
        }
        unset($projects);

        $result = [];
        foreach ($tasks as $task) {
            $taskId = $this->requireTaskId($task);
            $projects = $projectsByTask[$taskId] ?? [];
            if ($projects === []) {
                continue;
            }
            $result[] = [
                'id' => $taskId,
                'title' => $task->getTitle(),
                'projects' => $projects,
            ];
        }
        return ['tasks' => $result];
    }

    /**
     * Whether the actor sees the task through at least one owned or assigned
     * project. Missing and invisible tasks are deliberately indistinguishable.
     */
    public function isTaskVisible(int $actorId, int $taskId): bool
    {
        if ($taskId <= 0 || $this->taskEntityService->findOneById($taskId) === null) {
            return false;
        }
        return $this->visibleMemberships($taskId, $this->visibleProjectMap($actorId)) !== [];
    }

    /** @return array<int, ProjectEntity> Keyed by project ID. */
    private function visibleProjectMap(int $actorId): array
    {
        $list = $this->projectAccessService->listVisibleProjects($actorId);
        $map = [];
        foreach ([...$list['owned'], ...$list['assigned']] as $project) {
            $projectId = $project->getId();
            if ($projectId !== null) {
                $map[$projectId] = $project;
            }
        }
        return $map;
    }

    /**
     * @return array{0: TaskEntity, 1: array<int, ProjectEntity>}|null
     */
    private function resolveVisibleTaskByProjectId(int $actorId, string $projectIdValue): ?array
    {
        if (self::parseProjectIdSequence($projectIdValue) === null) {
            return null;
        }

        $membership = $this->projectTaskEntityService->findOneByProjectIdValue($projectIdValue);
        if ($membership === null) {
            return null;
        }
        $visibleProjects = $this->visibleProjectMap($actorId);
        // A task can be visible through another project while the membership
        // carrying this Project ID is still private. Do not use that fact to
        // disclose the requested Project ID or its detail.
        if (!isset($visibleProjects[$membership->getProjectId()])) {
            return null;
        }
        $task = $this->taskEntityService->findOneById($membership->getTaskId());
        if ($task === null) {
            return null;
        }
        return [$task, $visibleProjects];
    }

    /**
     * @param array<int, ProjectEntity> $visibleProjects
     * @return list<ProjectTaskEntity>
     */
    private function visibleMemberships(int $taskId, array $visibleProjects): array
    {
        $memberships = [];
        foreach ($this->projectTaskEntityService->findForTask($taskId) as $membership) {
            if (isset($visibleProjects[$membership->getProjectId()])) {
                $memberships[] = $membership;
            }
        }
        return $memberships;
    }

    /**
     * @param array<int, ProjectEntity> $visibleProjects
     * @return TaskEntity
     */
    private function requireVisibleTask(int $taskId, array $visibleProjects): TaskEntity
    {
        $task = $this->taskEntityService->findOneById($taskId);
        if ($task === null || $this->visibleMemberships($taskId, $visibleProjects) === []) {
            throw new ProjectTaskNotFoundException('Task not found.');
        }
        return $task;
    }

    private function createMembership(int $projectId, int $taskId, ?int $stateId): void
    {
        $project = $this->projectEntityService->findOneById($projectId)
            ?? throw new InvalidStateException('Project not found.');
        $state = $this->resolveState($projectId, $stateId);
        $stateIdValue = $state->getId()
            ?? throw new InvalidStateException('Project state ID must be set.');

        $sequence = $project->getNextTaskNumber();
        if ($sequence < 1) {
            throw new InvalidStateException('Project next task number must be positive.');
        }
        $project->setNextTaskNumber($sequence + 1);
        $this->projectEntityService->update($project);

        $now = new DateTime();
        try {
            $this->projectTaskEntityService->saveAsNew(new ProjectTaskEntity(
                id: null,
                projectId: $projectId,
                taskId: $taskId,
                stateId: $stateIdValue,
                projectIdValue: $project->getTaskShort() . '-' . $sequence,
                sequence: $sequence,
                added: $now,
                stateChangedAt: $now,
            ));
        } catch (PersistenceException $exception) {
            if (self::isProjectIdUniqueViolation($exception)) {
                throw new ProjectTaskConflictException(
                    'Project ID already exists; audit the duplicate before retrying.',
                );
            }
            throw $exception;
        }
    }

    private static function isProjectIdUniqueViolation(Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            if (str_contains($message, 'idx_project_task_project_id_value')
                || str_contains($message, 'uq_project_task_project_id_value')
                || str_contains($message, 'project_task.project_id_value')
            ) {
                return true;
            }
        }

        return false;
    }

    private function resolveState(int $projectId, ?int $stateId): ProjectStateEntity
    {
        if ($stateId !== null) {
            $state = $this->projectStateEntityService->findOneForProject($projectId, $stateId);
            if ($state === null) {
                throw new ProjectTaskValidationException('State not found in project.');
            }
            return $state;
        }

        return $this->projectStateEntityService->findOneByKind($projectId, ProjectStateKind::TODO)
            ?? throw new InvalidStateException('Project has no TODO state.');
    }

    /**
     * @param list<int> $projectIds
     * @return array<int, ProjectTaskFieldEntity> Keyed by field ID.
     */
    private function fieldsForProjects(array $projectIds): array
    {
        $fields = [];
        foreach ($this->projectTaskFieldEntityService->findForProjects($projectIds) as $field) {
            $fieldId = $field->getId();
            if ($fieldId !== null) {
                $fields[$fieldId] = $field;
            }
        }
        return $fields;
    }

    /**
     * @param array<int, ProjectTaskFieldEntity> $fields
     * @param array<int|string, mixed> $fieldValues
     */
    private function applyFieldValues(int $taskId, array $fields, array $fieldValues): void
    {
        $existingValues = [];
        foreach ($this->taskFieldValueEntityService->findForTask($taskId) as $value) {
            $existingValues[$value->getFieldId()] = $value;
        }

        // Raw keys such as 5 and "05" normalize to the same field ID. Apply
        // last-wins semantics so each field is written or deleted once.
        $normalizedFieldValues = [];
        foreach ($fieldValues as $rawFieldId => $rawValue) {
            $normalizedFieldValues[$this->normalizeFieldId($rawFieldId)] = $rawValue;
        }

        foreach ($normalizedFieldValues as $fieldId => $rawValue) {
            $field = $fields[$fieldId] ?? null;
            if ($field === null) {
                throw new ProjectTaskValidationException(
                    'Field does not belong to any project of the task.'
                );
            }
            $value = $this->normalizeFieldValue($field, $rawValue);
            if ($value === null) {
                $this->taskFieldValueEntityService->deleteOne($taskId, $fieldId);
                continue;
            }

            $existing = $existingValues[$fieldId] ?? null;
            if ($existing === null) {
                $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
                    id: null,
                    taskId: $taskId,
                    fieldId: $fieldId,
                    value: $value,
                ));
                continue;
            }
            $existing->setValue($value);
            $this->taskFieldValueEntityService->update($existing);
        }
    }

    private function normalizeFieldValue(ProjectTaskFieldEntity $field, mixed $value): ?string
    {
        return ProjectFieldValueRules::normalize(
            $field->getFieldType(),
            $value,
            $this->parseFieldOptions($field->getOptions()),
        );
    }

    /** @return list<string> */
    private function parseFieldOptions(?string $rawOptions): array
    {
        if ($rawOptions === null || trim($rawOptions) === '') {
            return [];
        }
        $decoded = json_decode($rawOptions, true);
        if (is_array($decoded)) {
            $options = [];
            foreach ($decoded as $option) {
                if (is_string($option) || is_int($option) || is_float($option)) {
                    $options[] = (string)$option;
                }
            }
            return $options;
        }
        return $rawOptions
            |> explode(',', ?)
            |> array_map(trim(...), ?)
            |> array_filter(?, static fn(string $option): bool => $option !== '')
            |> array_values(...);
    }

    /** @return array<string, mixed>|null */
    private function buildTaskDetailForActor(
        int  $actorId,
        int  $taskId,
        bool $allowEmptyProjects = false,
    ): ?array
    {
        $task = $this->taskEntityService->findOneById($taskId);
        if ($task === null) {
            return null;
        }
        $visibleProjects = $this->visibleProjectMap($actorId);
        $memberships = $this->visibleMemberships($taskId, $visibleProjects);
        if ($memberships === [] && !$allowEmptyProjects) {
            return null;
        }
        return $this->buildTaskDetail($task, $visibleProjects);
    }

    /**
     * @param array<int, ProjectEntity> $visibleProjects
     * @return array<string, mixed>
     */
    private function buildTaskDetail(TaskEntity $task, array $visibleProjects): array
    {
        $taskId = $this->requireTaskId($task);
        $summary = $this->buildTaskSummaries([$task], $visibleProjects)[$taskId];
        $statesByProject = $this->loadStatesForProjects(array_column($summary['projects'], 'projectId'));
        foreach ($summary['projects'] as &$project) {
            $states = [];
            foreach ($statesByProject[$project['projectId']] ?? [] as $state) {
                if ($state->getId() === null) {
                    continue;
                }
                $states[] = [
                    'id' => $state->getId(),
                    'name' => $state->getName(),
                    'kind' => $state->getKind()->value,
                    'position' => $state->getPosition(),
                ];
            }
            $project['states'] = $states;
        }
        unset($project);
        $dependencyIds = array_map(
            static fn(TaskDependencyEntity $dependency): int => $dependency->getDependsOnTaskId(),
            $this->taskDependencyEntityService->findForTask($taskId),
        );
        $summary['dependencies'] = $this->buildRelatedTasks($dependencyIds, $visibleProjects);
        $summary['hiddenDependencyCount'] = $this->countHiddenRelatedTasks($dependencyIds, $visibleProjects);
        $summary['dependents'] = $this->buildDependents($taskId, $visibleProjects);
        $summary['availableFields'] = $this->buildAvailableFields($taskId, $visibleProjects);
        return $summary;
    }

    /**
     * Counts dependencies that have no project visible to the actor, keyed by
     * task ID. Titles and projects stay hidden; only the count is exposed so
     * clients can explain a transition blocked by invisible dependencies.
     *
     * @param list<int> $taskIds
     * @return array<int, int> Task ID => hidden dependency count.
     */
    public function countHiddenDependencies(int $actorId, array $taskIds): array
    {
        $taskIds = $taskIds
            |> array_filter(?, static fn(int $taskId): bool => $taskId > 0)
            |> array_unique(...)
            |> array_values(...);
        if ($taskIds === []) {
            return [];
        }

        $dependencyIdsByTask = [];
        $relatedTaskIds = [];
        foreach ($this->taskDependencyEntityService->findForTaskIds($taskIds) as $dependency) {
            $dependencyIdsByTask[$dependency->getTaskId()][] = $dependency->getDependsOnTaskId();
            $relatedTaskIds[] = $dependency->getDependsOnTaskId();
        }
        $visibleRelatedTaskIds = $this->visibleRelatedTaskIds(
            $relatedTaskIds,
            $this->visibleProjectMap($actorId),
        );

        $counts = [];
        foreach ($dependencyIdsByTask as $taskId => $dependencyIds) {
            $counts[$taskId] = $dependencyIds
                |> array_filter(
                    ?,
                    static fn(int $dependencyId): bool => !isset($visibleRelatedTaskIds[$dependencyId]),
                )
                |> count(...);
        }
        return $counts;
    }

    /**
     * @param list<int> $relatedTaskIds
     * @param array<int, ProjectEntity> $visibleProjects
     */
    private function countHiddenRelatedTasks(array $relatedTaskIds, array $visibleProjects): int
    {
        $visibleRelatedTaskIds = $this->visibleRelatedTaskIds($relatedTaskIds, $visibleProjects);
        return $relatedTaskIds
            |> array_unique(...)
            |> array_filter(
                ?,
                static fn(int $relatedTaskId): bool => !isset($visibleRelatedTaskIds[$relatedTaskId]),
            )
            |> count(...);
    }

    /**
     * @param list<int> $relatedTaskIds
     * @param array<int, ProjectEntity> $visibleProjects
     * @return array<int, true> Visible related task IDs, keyed by task ID.
     */
    private function visibleRelatedTaskIds(array $relatedTaskIds, array $visibleProjects): array
    {
        if ($relatedTaskIds === []) {
            return [];
        }
        $visibleRelatedTaskIds = [];
        foreach ($this->projectTaskEntityService->findForTaskIds($relatedTaskIds) as $membership) {
            if (isset($visibleProjects[$membership->getProjectId()])) {
                $visibleRelatedTaskIds[$membership->getTaskId()] = true;
            }
        }
        return $visibleRelatedTaskIds;
    }

    /**
     * @param array<int, ProjectEntity> $visibleProjects
     * @return list<array<string, mixed>>
     */
    private function buildDependents(int $taskId, array $visibleProjects): array
    {
        return $this->buildRelatedTasks(
            array_map(
                static fn(TaskDependencyEntity $dependency): int => $dependency->getTaskId(),
                $this->taskDependencyEntityService->findDependentsOf($taskId),
            ),
            $visibleProjects,
        );
    }

    /**
     * @param list<int> $relatedTaskIds
     * @param array<int, ProjectEntity> $visibleProjects
     * @return list<array<string, mixed>>
     */
    private function buildRelatedTasks(array $relatedTaskIds, array $visibleProjects): array
    {
        if ($relatedTaskIds === []) {
            return [];
        }
        $tasks = $this->taskEntityService->findByIds($relatedTaskIds);
        $orderedTasks = [];
        foreach ($relatedTaskIds as $relatedTaskId) {
            if (isset($tasks[$relatedTaskId])) {
                $orderedTasks[] = $tasks[$relatedTaskId];
            }
        }
        $summaries = $this->buildTaskSummaries($orderedTasks, $visibleProjects);

        $result = [];
        foreach ($orderedTasks as $relatedTask) {
            $relatedTaskId = $this->requireTaskId($relatedTask);
            $summary = $summaries[$relatedTaskId] ?? null;
            if ($summary === null || $summary['projects'] === []) {
                continue;
            }
            $result[] = [
                'id' => $relatedTaskId,
                'title' => $summary['title'],
                'projects' => $summary['projects'],
            ];
        }
        return $result;
    }

    /**
     * @param array<int, ProjectEntity> $visibleProjects
     * @return list<array<string, mixed>>
     */
    private function buildAvailableFields(int $taskId, array $visibleProjects): array
    {
        $projectIds = [];
        foreach ($this->visibleMemberships($taskId, $visibleProjects) as $membership) {
            $projectIds[$membership->getProjectId()] = $membership->getProjectId();
        }
        if ($projectIds === []) {
            return [];
        }

        $fields = [];
        foreach ($this->projectTaskFieldEntityService->findForProjects(array_values($projectIds)) as $field) {
            if ($field->getId() === null) {
                continue;
            }
            $fields[] = [
                'id' => $field->getId(),
                'projectId' => $field->getProjectId(),
                'name' => $field->getName(),
                'fieldType' => $field->getFieldType()->value,
                'options' => $this->parseFieldOptions($field->getOptions()),
                'required' => $field->getRequired() === 1,
                'position' => $field->getPosition(),
            ];
        }
        return $fields;
    }

    /**
     * @param list<TaskEntity> $tasks
     * @param array<int, ProjectEntity> $visibleProjects
     * @return array<int, array<string, mixed>> Keyed by task ID, input order.
     */
    private function buildTaskSummaries(array $tasks, array $visibleProjects): array
    {
        if ($tasks === []) {
            return [];
        }
        $taskIds = array_map($this->requireTaskId(...), $tasks);

        $membershipsByTask = [];
        $projectIdsByTask = [];
        $stateProjectIds = [];
        foreach ($this->projectTaskEntityService->findForTaskIds($taskIds) as $membership) {
            if (!isset($visibleProjects[$membership->getProjectId()])) {
                continue;
            }
            $taskId = $membership->getTaskId();
            $membershipsByTask[$taskId][] = $membership;
            $projectIdsByTask[$taskId][$membership->getProjectId()] = true;
            $stateProjectIds[$membership->getProjectId()] = true;
        }
        $fieldProjectIds = [];
        if ($stateProjectIds !== []) {
            foreach ($this->projectTaskFieldEntityService->findForProjects(array_keys($stateProjectIds)) as $field) {
                if ($field->getId() !== null) {
                    $fieldProjectIds[$field->getId()] = $field->getProjectId();
                }
            }
        }
        $valuesByTask = [];
        foreach ($this->taskFieldValueEntityService->findForTasks($taskIds) as $value) {
            $fieldProjectId = $fieldProjectIds[$value->getFieldId()] ?? null;
            if ($fieldProjectId === null || !isset($projectIdsByTask[$value->getTaskId()][$fieldProjectId])) {
                continue;
            }
            $valuesByTask[$value->getTaskId()][] = $value;
        }
        $statesByProject = $this->loadStatesForProjects(array_keys($stateProjectIds));

        $summaries = [];
        foreach ($tasks as $task) {
            $taskId = $this->requireTaskId($task);
            $summaries[$taskId] = $this->buildTaskSummary(
                $task,
                $membershipsByTask[$taskId] ?? [],
                $valuesByTask[$taskId] ?? [],
                $visibleProjects,
                $statesByProject,
            );
        }
        return $summaries;
    }

    /**
     * @param list<ProjectTaskEntity> $memberships
     * @param list<TaskFieldValueEntity> $fieldValues
     * @param array<int, ProjectEntity> $visibleProjects
     * @param array<int, array<int, ProjectStateEntity>> $statesByProject
     * @return array<string, mixed>
     */
    private function buildTaskSummary(
        TaskEntity $task,
        array      $memberships,
        array      $fieldValues,
        array      $visibleProjects,
        array      $statesByProject,
    ): array
    {
        $projects = [];
        foreach ($memberships as $membership) {
            $projectId = $membership->getProjectId();
            $project = $visibleProjects[$projectId] ?? null;
            if ($project === null) {
                continue;
            }
            $state = $statesByProject[$projectId][$membership->getStateId()] ?? null;
            if ($state === null) {
                throw new InvalidStateException('Task membership references a missing state.');
            }
            $projects[] = [
                'projectId' => $projectId,
                'projectName' => $project->getName(),
                'slug' => $project->getSlug(),
                'projectIdValue' => $membership->getProjectIdValue(),
                'stateId' => $membership->getStateId(),
                'stateName' => $state->getName(),
                'stateKind' => $state->getKind()->value,
                'position' => $state->getPosition(),
            ];
        }

        $mappedFieldValues = [];
        foreach ($fieldValues as $fieldValue) {
            $mappedFieldValues[$fieldValue->getFieldId()] = $fieldValue->getValue();
        }

        return [
            'id' => $this->requireTaskId($task),
            'title' => $task->getTitle(),
            'description' => $task->getDescription(),
            'priority' => $task->getPriority(),
            'revision' => $task->getRevision(),
            'created' => $task->getCreated()->format(DateTimeFormat::SQL),
            'updated' => $task->getUpdated()->format(DateTimeFormat::SQL),
            'projects' => $projects,
            'fieldValues' => $mappedFieldValues,
        ];
    }

    /**
     * @param list<int> $projectIds
     * @return array<int, array<int, ProjectStateEntity>> Project ID => state ID => state.
     */
    private function loadStatesForProjects(array $projectIds): array
    {
        $states = [];
        foreach ($projectIds |> array_unique(...) |> array_values(...) as $projectId) {
            foreach ($this->projectStateEntityService->findForProject($projectId) as $state) {
                $stateId = $state->getId();
                if ($stateId !== null) {
                    $states[$projectId][$stateId] = $state;
                }
            }
        }
        return $states;
    }

    /**
     * @param array<int, ProjectStateEntity> $states Project state ID => state.
     */
    private function assertDependenciesDoneForTransitionWithStates(
        int               $projectId,
        int               $taskId,
        ProjectStateEntity $targetState,
        array             $states,
        ProjectStateEntity $wipState,
    ): void {
        if ($targetState->getPosition() < $wipState->getPosition()) {
            return;
        }
        $dependencyIds = array_map(
            static fn(TaskDependencyEntity $dependency): int => $dependency->getDependsOnTaskId(),
            $this->taskDependencyEntityService->findForTask($taskId),
        );
        $this->assertDependenciesDoneInProject($projectId, $dependencyIds, $states);
    }

    /**
     * @param list<int> $dependencyIds
     * @param array<int, ProjectStateEntity> $states Project state ID => state.
     */
    private function assertDependenciesDoneInProject(
        int   $projectId,
        array $dependencyIds,
        array $states,
    ): void
    {
        foreach ($dependencyIds as $dependencyId) {
            $dependencyMembership = $this->projectTaskEntityService->findOne($projectId, $dependencyId);
            if ($dependencyMembership === null) {
                throw new ProjectTaskConflictException(
                    'A dependency does not belong to the project.'
                );
            }
            $dependencyState = $states[$dependencyMembership->getStateId()] ?? null;
            if ($dependencyState === null
                || $dependencyState->getKind() !== ProjectStateKind::DONE) {
                throw new ProjectTaskConflictException(
                    'All dependencies must be Done in the project.'
                );
            }
        }
    }

    private function wouldCreateCycle(int $taskId, int $dependsOnTaskId): bool
    {
        $stack = [$dependsOnTaskId];
        $visited = [];
        while ($stack !== []) {
            $current = (int)array_pop($stack);
            if ($current === $taskId) {
                return true;
            }
            if (isset($visited[$current])) {
                continue;
            }
            $visited[$current] = true;
            foreach ($this->taskDependencyEntityService->findForTask($current) as $dependency) {
                $stack[] = $dependency->getDependsOnTaskId();
            }
        }
        return false;
    }

    private function normalizeTitle(string $title): string
    {
        if (!mb_check_encoding($title, 'UTF-8')) {
            throw new ProjectTaskValidationException('Title must be valid UTF-8.');
        }
        $title = mb_trim($title);
        if (mb_strlen($title) > self::MAX_TITLE_LENGTH) {
            throw new ProjectTaskValidationException('Title must not exceed 255 characters.');
        }
        return $title;
    }

    private function validateDescription(string $description): void
    {
        if (!mb_check_encoding($description, 'UTF-8')) {
            throw new ProjectTaskValidationException('Description must be valid UTF-8.');
        }
        if (mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH) {
            throw new ProjectTaskValidationException('Description is too long.');
        }
    }

    private function validatePriority(int $priority): void
    {
        if ($priority < 1 || $priority > 10) {
            throw new ProjectTaskValidationException(
                'Priority must be between 1 (highest) and 10 (lowest).'
            );
        }
    }

    /** @param array<int|string, mixed> $projectIds @return list<int> */
    private function normalizeProjectIds(array $projectIds): array
    {
        $normalized = [];
        foreach ($projectIds as $projectId) {
            $projectId = $this->normalizePositiveId($projectId, 'projectIds');
            $normalized[$projectId] = $projectId;
        }
        return array_values($normalized);
    }

    private static function parseProjectIdSequence(string $projectIdValue): ?int
    {
        if (preg_match(self::PROJECT_ID_PATTERN, $projectIdValue, $matches) !== 1) {
            return null;
        }
        $sequence = self::parseNumericId($matches[2]);
        return $sequence !== null && $sequence > 0 ? $sequence : null;
    }

    /** @param array<int|string, mixed> $taskIdentifiers @return list<int> */
    private function normalizeTaskIdentifiers(int $actorId, array $taskIdentifiers, string $name): array
    {
        $normalized = [];
        foreach ($taskIdentifiers as $identifier) {
            $taskId = $this->normalizeTaskIdentifier($actorId, $identifier, $name);
            $normalized[$taskId] = $taskId;
        }
        return array_values($normalized);
    }

    private function normalizeTaskIdentifier(int $actorId, mixed $identifier, string $name): int
    {
        if (is_int($identifier)) {
            if ($identifier > 0) {
                return $identifier;
            }
            throw new ProjectTaskValidationException("$name must contain positive task IDs or Project IDs.");
        }
        if (!is_string($identifier) || $identifier === '') {
            throw new ProjectTaskValidationException("$name must contain positive task IDs or Project IDs.");
        }
        $numericTaskId = self::parseNumericId(trim($identifier));
        if ($numericTaskId !== null) {
            if ($numericTaskId > 0) {
                return $numericTaskId;
            }
            throw new ProjectTaskValidationException("$name must contain positive task IDs or Project IDs.");
        }
        if (self::parseProjectIdSequence($identifier) === null) {
            throw new ProjectTaskValidationException("$name must contain positive task IDs or Project IDs.");
        }
        return $this->getTaskIdByProjectId($actorId, $identifier)
            ?? throw new ProjectTaskNotFoundException('Task not found.');
    }

    /**
     * @param array<int|string, int|string|null> $initialStates
     * @param list<int> $projectIds
     * @return array<int, int|null>
     */
    private function normalizeInitialStates(array $initialStates, array $projectIds): array
    {
        $normalized = [];
        foreach ($initialStates as $rawProjectId => $rawStateId) {
            $projectId = $this->normalizePositiveId($rawProjectId, 'initialStates');
            if (!in_array($projectId, $projectIds, true)) {
                throw new ProjectTaskValidationException(
                    'initialStates may only reference projects of the task.'
                );
            }
            $normalized[$projectId] = $rawStateId === null
                ? null
                : $this->normalizePositiveId($rawStateId, 'initialStates');
        }
        return $normalized;
    }

    private function normalizePositiveId(mixed $value, string $name): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value !== '' && ctype_digit($value)) {
                $intValue = (int)$value;
                if ($intValue > 0) {
                    return $intValue;
                }
            }
        }
        throw new ProjectTaskValidationException("$name must contain positive integers.");
    }

    private function normalizeFieldId(int|string $fieldId): int
    {
        return $this->normalizePositiveId($fieldId, 'fieldValues');
    }

    /**
     * @return list<array{fieldId: int, fieldType: string, value: string}>
     */
    private function normalizeSearchFieldFilters(?int $projectId, mixed $fieldValues): array
    {
        if ($fieldValues === null || $fieldValues === []) {
            return [];
        }
        if (!is_array($fieldValues)) {
            throw new ProjectTaskValidationException('Custom field filters must be an object.');
        }
        if ($projectId === null) {
            throw new ProjectTaskValidationException('Custom field filters require a projectId.');
        }

        return $this->projectTaskFieldFilterService->normalize($projectId, $fieldValues);
    }

    private function optionalPositiveInt(mixed $value, string $name): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        return $this->normalizePositiveId($value, $name);
    }

    private function optionalString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    private function optionalPriority(mixed $value, string $name): ?int
    {
        $priority = $this->optionalPositiveInt($value, $name);
        if ($priority !== null && ($priority < 1 || $priority > 10)) {
            throw new ProjectTaskValidationException(
                "$name must be between 1 (highest) and 10 (lowest)."
            );
        }
        return $priority;
    }

    private function normalizeDateFilter(mixed $value, string $name, bool $exclusive = false): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new ProjectTaskValidationException("$name must use Y-m-d.");
        }
        $date = CalendarDate::tryParse($value);
        if ($date === null) {
            if (!CalendarDate::matchesFormat($value)) {
                throw new ProjectTaskValidationException("$name must use Y-m-d.");
            }
            throw new ProjectTaskValidationException("$name must be a valid date.");
        }
        if ($exclusive) {
            $date = $date->modify('+1 day');
        }
        return $date->format(DateTimeFormat::SQL);
    }

    private function normalizePage(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 1;
        }
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new ProjectTaskValidationException('page must be a positive integer.');
        }
        $page = (int)$value;
        if ($page < 1) {
            throw new ProjectTaskValidationException('page must be a positive integer.');
        }
        return min($page, self::MAX_PAGE);
    }

    private function normalizePerPage(mixed $value): int
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_PER_PAGE;
        }
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new ProjectTaskValidationException('perPage must be a positive integer.');
        }
        $perPage = (int)$value;
        if ($perPage < 1) {
            throw new ProjectTaskValidationException('perPage must be a positive integer.');
        }
        return min($perPage, self::MAX_PER_PAGE);
    }

    private function requireTaskId(TaskEntity $task): int
    {
        return $task->getId() ?? throw new InvalidStateException('Task ID must be set.');
    }
}

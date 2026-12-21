<?php
declare(strict_types=1);

namespace SmolCms\Service\Project;

use DateTime;
use PDO;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Persistence\ProjectEntity;
use SmolCms\Data\Persistence\ProjectMemberEntity;
use SmolCms\Data\Persistence\ProjectStateEntity;
use SmolCms\Data\Persistence\ProjectTaskEntity;
use SmolCms\Data\Persistence\ProjectTaskFieldEntity;
use SmolCms\Data\Persistence\TaskEntity;
use SmolCms\Exception\BadRequestException;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\DB\ProjectMemberEntityService;
use SmolCms\Service\DB\ProjectStateEntityService;
use SmolCms\Service\DB\ProjectTaskEntityService;
use SmolCms\Service\DB\ProjectTaskFieldEntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\SqlHelper;
use SmolCms\Service\DB\TaskCommentEntityService;
use SmolCms\Service\DB\TaskEntityService;
use SmolCms\Service\DB\TaskFieldValueEntityService;
use SmolCms\Service\Project\Exception\ProjectConflictException;
use SmolCms\Service\Project\Exception\ProjectForbiddenException;
use SmolCms\Service\Project\Exception\ProjectNotFoundException;

/**
 * Project domain operations: ownership and membership, ordered states, dynamic
 * field definitions, and the board projection used by the SPA.
 *
 * Visibility is owner OR assigned member. Every visible member may perform every
 * operation except ownership transfer, which stays owner-only.
 */
readonly class ProjectService extends EntityService
{
    public const int NAME_MAX_LENGTH = 100;
    public const int SLUG_MAX_LENGTH = 40;
    public const int TASK_SHORT_MAX_LENGTH = 10;
    public const int STATE_NAME_MAX_LENGTH = 100;
    public const int FIELD_NAME_MAX_LENGTH = 100;
    public const int FIELD_OPTION_MAX_LENGTH = 100;
    public const int BOARD_QUERY_MAX_LENGTH = 255;
    public const int LIST_QUERY_MIN_LENGTH = 3;
    public const int LIST_QUERY_MAX_LENGTH = 100;
    public const int LIST_QUERY_LIMIT = 5;
    public const int DEFAULT_DONE_LIMIT = 10;
    public const int MAX_DONE_LIMIT = 50;

    public const string SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/Di';
    public const string TASK_SHORT_PATTERN = '/^[A-Z][A-Z0-9]{0,9}$/Di';

    public function __construct(
        PDO                                  $pdo,
        CaseConverter                        $caseConverter,
        QueryBuilder                         $queryBuilder,
        EntityAttributeProcessor             $entityAttributeProcessor,
        private ProjectEntityService          $projectEntityService,
        private ProjectMemberEntityService    $projectMemberEntityService,
        private ProjectStateEntityService     $projectStateEntityService,
        private ProjectTaskFieldEntityService $projectTaskFieldEntityService,
        private ProjectTaskEntityService      $projectTaskEntityService,
        private TaskEntityService             $taskEntityService,
        private TaskFieldValueEntityService   $taskFieldValueEntityService,
        private TaskCommentEntityService      $taskCommentEntityService,
        private ProjectAccessService          $projectAccessService,
        private ProjectTaskFieldFilterService $projectTaskFieldFilterService,
        private TaskService                   $taskService,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /**
     * @return array{project: array<string, mixed>, isOwner: bool}
     */
    public function createProject(int $actorId, string $name, string $slug, string $taskShort): array
    {
        $normalizedName = self::normalizeName($name, self::NAME_MAX_LENGTH);
        $normalizedSlug = self::normalizeSlug($slug);
        $normalizedTaskShort = self::normalizeTaskShort($taskShort);

        return $this->withinTransaction(function () use (
            $actorId,
            $normalizedName,
            $normalizedSlug,
            $normalizedTaskShort,
        ): array {
            if ($this->projectEntityService->findOneBySlug($normalizedSlug) !== null) {
                throw new ProjectConflictException('A project with this slug already exists.');
            }
            if ($this->projectEntityService->findOneByTaskShort($normalizedTaskShort) !== null) {
                throw new ProjectConflictException('A project with this task short already exists.');
            }

            $project = new ProjectEntity(
                id: null,
                name: $normalizedName,
                slug: $normalizedSlug,
                taskShort: $normalizedTaskShort,
                ownerId: $actorId,
                nextTaskNumber: 1,
                created: new DateTime(),
            );
            try {
                $this->projectEntityService->saveAsNew($project);
            } catch (PersistenceException $exception) {
                if (SqlHelper::isUniqueConstraintViolation($exception)) {
                    throw new ProjectConflictException(self::projectCreateConflictMessage($exception));
                }
                throw $exception;
            }

            foreach (self::defaultStates() as $position => [$stateName, $kind]) {
                $this->projectStateEntityService->saveAsNew(new ProjectStateEntity(
                    id: null,
                    projectId: self::requireProjectId($project),
                    name: $stateName,
                    kind: $kind,
                    position: $position + 1,
                ));
            }

            return $this->buildDetail($project, $actorId);
        });
    }

    /**
     * Without a query this retains the original owned/assigned listing. A query
     * selects five projects globally by folded name/ID, then splits those same
     * rows back into the existing response shape.
     *
     * @return array{owned: list<array<string, mixed>>, assigned: list<array<string, mixed>>}
     */
    public function listVisibleProjects(int $actorId, ?string $query = null): array
    {
        $projects = $this->projectAccessService->listVisibleProjects($actorId);
        if ($query === null) {
            return [
                'owned' => $projects['owned']
                    |> array_map($this->buildSummary(?, $actorId), ?),
                'assigned' => $projects['assigned']
                    |> array_map($this->buildSummary(?, $actorId), ?),
            ];
        }

        $query = mb_trim($query);
        $length = mb_strlen($query);
        if ($length < self::LIST_QUERY_MIN_LENGTH || $length > self::LIST_QUERY_MAX_LENGTH) {
            throw new BadRequestException(sprintf(
                'The project search must contain between %d and %d characters.',
                self::LIST_QUERY_MIN_LENGTH,
                self::LIST_QUERY_MAX_LENGTH,
            ));
        }

        $foldedQuery = SqlHelper::foldCase($query);
        $matching = [];
        foreach ([...$projects['owned'], ...$projects['assigned']] as $project) {
            if (str_contains(SqlHelper::foldCase($project->getName()), $foldedQuery)) {
                $matching[] = $project;
            }
        }
        usort($matching, static function (ProjectEntity $left, ProjectEntity $right): int {
            $nameComparison = strcmp(
                SqlHelper::foldCase($left->getName()),
                SqlHelper::foldCase($right->getName()),
            );
            return $nameComparison !== 0
                ? $nameComparison
                : $left->getId() <=> $right->getId();
        });

        $result = ['owned' => [], 'assigned' => []];
        foreach (array_slice($matching, 0, self::LIST_QUERY_LIMIT) as $project) {
            $shape = $project->getOwnerId() === $actorId ? 'owned' : 'assigned';
            $result[$shape][] = $this->buildSummary($project, $actorId);
        }
        return $result;
    }

    /**
     * @return array{project: array<string, mixed>, isOwner: bool}|null
     */
    public function getProjectDetail(int $actorId, int $projectId): ?array
    {
        $project = $this->findVisibleProject($actorId, $projectId);
        if ($project === null) {
            return null;
        }

        return $this->buildDetail($project, $actorId);
    }

    /**
     * @return array{project: array<string, mixed>, isOwner: bool}|null
     */
    public function renameProject(int $actorId, int $projectId, string $name): ?array
    {
        $normalizedName = self::normalizeName($name, self::NAME_MAX_LENGTH);
        $project = $this->findVisibleProject($actorId, $projectId);
        if ($project === null) {
            return null;
        }

        $expectedName = $project->getName();
        $updatedProject = $this->withinTransaction(function () use (
            $actorId,
            $projectId,
            $normalizedName,
            $expectedName,
        ): ?ProjectEntity {
            // Revalidate visibility and reload after BEGIN IMMEDIATE. The old
            // name is only an optimistic predicate; no stale row is written.
            $currentProject = $this->findVisibleProject($actorId, $projectId);
            if ($currentProject === null) {
                return null;
            }
            if ($currentProject->getName() === $normalizedName) {
                return $currentProject;
            }
            if (!$this->projectEntityService->updateName(
                $projectId,
                $expectedName,
                $normalizedName,
            )) {
                throw new ProjectConflictException('The project name changed; reload and try again.');
            }

            $currentProject->setName($normalizedName);
            return $currentProject;
        });

        return $updatedProject === null ? null : $this->buildDetail($updatedProject, $actorId);
    }

    /**
     * @return array{project: array<string, mixed>, isOwner: bool}
     */
    public function addMember(int $actorId, int $projectId, int $userId): array
    {
        $project = $this->requireVisibleProject($actorId, $projectId);
        if ($userId < 1) {
            throw new BadRequestException('User ID must be a positive integer.');
        }
        if ($this->projectAccessService->userById($userId) === null) {
            throw new ProjectNotFoundException('The user to assign does not exist.');
        }
        if ($project->getOwnerId() === $userId) {
            throw new ProjectConflictException('The project owner cannot also be an assigned member.');
        }

        $this->withinTransaction(function () use ($projectId, $userId): void {
            if ($this->projectMemberEntityService->findOne($projectId, $userId) !== null) {
                throw new ProjectConflictException('The user is already assigned to this project.');
            }

            try {
                $this->projectMemberEntityService->saveAsNew(new ProjectMemberEntity(
                    id: null,
                    projectId: $projectId,
                    userId: $userId,
                    added: new DateTime(),
                ));
            } catch (PersistenceException $exception) {
                if (SqlHelper::isUniqueConstraintViolation($exception)) {
                    throw new ProjectConflictException('The user is already assigned to this project.');
                }
                throw $exception;
            }
        });

        return $this->buildDetail($project, $actorId);
    }

    public function removeMember(int $actorId, int $projectId, int $userId): bool
    {
        $project = $this->requireVisibleProject($actorId, $projectId);
        if ($userId < 1 || $userId === $project->getOwnerId()) {
            return false;
        }

        return $this->projectMemberEntityService->deleteForProjectAndUser($projectId, $userId);
    }

    /**
     * @return array{project: array<string, mixed>, isOwner: bool}
     */
    public function transferOwnership(int $actorId, int $projectId, int $newOwnerId): array
    {
        $project = $this->requireVisibleProject($actorId, $projectId);
        if (!$this->projectAccessService->isOwner($project, $actorId)) {
            throw new ProjectForbiddenException('Only the project owner may transfer ownership.');
        }
        if ($this->projectAccessService->userById($newOwnerId) === null) {
            throw new ProjectNotFoundException('The new owner does not exist.');
        }
        if ($newOwnerId === $project->getOwnerId()) {
            throw new ProjectConflictException('The user already owns this project.');
        }

        $updatedProject = $this->withinTransaction(function () use ($actorId, $projectId, $newOwnerId): ProjectEntity {
            // The initial checks are only an early rejection path. Re-read after
            // BEGIN IMMEDIATE so an overlapping transfer cannot authorize a stale owner.
            $currentProject = $this->projectEntityService->findOneById($projectId);
            if ($currentProject === null) {
                throw new ProjectNotFoundException('The project does not exist.');
            }
            if (!$this->projectAccessService->isOwner($currentProject, $actorId)) {
                throw new ProjectForbiddenException('Only the project owner may transfer ownership.');
            }
            if ($this->projectAccessService->userById($newOwnerId) === null) {
                throw new ProjectNotFoundException('The new owner does not exist.');
            }
            if ($newOwnerId === $currentProject->getOwnerId()) {
                throw new ProjectConflictException('The user already owns this project.');
            }

            $previousOwnerId = $currentProject->getOwnerId();
            if (!$this->projectEntityService->transferOwner($projectId, $previousOwnerId, $newOwnerId)) {
                throw new ProjectConflictException('The project ownership changed; reload and try again.');
            }

            if ($this->projectMemberEntityService->findOne($projectId, $previousOwnerId) === null) {
                $this->projectMemberEntityService->saveAsNew(new ProjectMemberEntity(
                    id: null,
                    projectId: $projectId,
                    userId: $previousOwnerId,
                    added: new DateTime(),
                ));
            }
            $this->projectMemberEntityService->deleteForProjectAndUser($projectId, $newOwnerId);

            $currentProject->setOwnerId($newOwnerId);
            return $currentProject;
        });

        return $this->buildDetail($updatedProject, $actorId);
    }

    /**
     * @return list<array{id: int, name: string, kind: string, position: int}>|null
     */
    public function getStates(int $actorId, int $projectId): ?array
    {
        if ($this->findVisibleProject($actorId, $projectId) === null) {
            return null;
        }

        return $this->buildStates($projectId);
    }

    /**
     * @return list<array{id: int, name: string, kind: string, position: int}>
     */
    public function createState(
        int              $actorId,
        int              $projectId,
        string           $name,
        ProjectStateKind $kind = ProjectStateKind::CUSTOM,
    ): array {
        $this->requireVisibleProject($actorId, $projectId);
        $normalizedName = self::normalizeName($name, self::STATE_NAME_MAX_LENGTH);

        $this->withinTransaction(function () use ($projectId, $normalizedName, $kind): void {
            if ($this->projectStateEntityService->findOneByName($projectId, $normalizedName) !== null) {
                throw new ProjectConflictException('A state with this name already exists in the project.');
            }
            if ($kind->isMandatory()
                && $this->projectStateEntityService->findOneByKind($projectId, $kind) !== null
            ) {
                throw new ProjectConflictException('This mandatory state kind already exists in the project.');
            }

            $states = $this->projectStateEntityService->findForProject($projectId);
            $position = 1;
            foreach ($states as $state) {
                $position = max($position, $state->getPosition() + 1);
            }

            try {
                $this->projectStateEntityService->saveAsNew(new ProjectStateEntity(
                    id: null,
                    projectId: $projectId,
                    name: $normalizedName,
                    kind: $kind,
                    position: $position,
                ));
            } catch (PersistenceException $exception) {
                if (!SqlHelper::isUniqueConstraintViolation($exception)) {
                    throw $exception;
                }
                throw new ProjectConflictException(
                    self::isMandatoryStateKindConflict($exception)
                        ? 'This mandatory state kind already exists in the project.'
                        : 'A state with this name already exists in the project.',
                );
            }
        });

        return $this->buildStates($projectId);
    }

    /**
     * Removes a custom state and moves its tasks to the required replacement state.
     *
     * @return list<array{id: int, name: string, kind: string, position: int}>
     */
    public function removeState(
        int $actorId,
        int $projectId,
        int $stateId,
        int $replacementStateId,
    ): array {
        $this->requireVisibleProject($actorId, $projectId);

        $state = $this->projectStateEntityService->findOneForProject($projectId, $stateId);
        if ($state === null) {
            throw new ProjectNotFoundException('The state does not exist in this project.');
        }
        if ($state->isMandatory()) {
            throw new ProjectConflictException('Mandatory states cannot be removed.');
        }
        if ($replacementStateId === $stateId) {
            throw new BadRequestException('The replacement state must differ from the removed state.');
        }
        if ($this->projectStateEntityService->findOneForProject($projectId, $replacementStateId) === null) {
            throw new BadRequestException('The replacement state does not exist in this project.');
        }

        $this->withinTransaction(function () use ($actorId, $projectId, $stateId, $replacementStateId): void {
            // Revalidate the project and both state bindings after taking the
            // write lock, then check every task before changing any membership.
            $this->requireVisibleProject($actorId, $projectId);
            $currentState = $this->projectStateEntityService->findOneForProject($projectId, $stateId);
            if ($currentState === null) {
                throw new ProjectNotFoundException('The state does not exist in this project.');
            }
            if ($currentState->isMandatory()) {
                throw new ProjectConflictException('Mandatory states cannot be removed.');
            }
            $replacementState = $this->projectStateEntityService->findOneForProject(
                $projectId,
                $replacementStateId,
            );
            if ($replacementState === null) {
                throw new BadRequestException('The replacement state does not exist in this project.');
            }

            $memberships = $this->projectTaskEntityService->findForProjectState($projectId, $stateId);
            foreach ($memberships as $membership) {
                $this->taskService->assertDependenciesDoneForTransition(
                    $projectId,
                    $membership->getTaskId(),
                    $replacementState,
                );
            }

            $now = new DateTime();
            foreach ($memberships as $membership) {
                $membership->setStateId($replacementStateId);
                $membership->setStateChangedAt($now);
                $this->projectTaskEntityService->update($membership);
            }
            $this->projectStateEntityService->deleteOneForProject($projectId, $stateId);
        });

        return $this->buildStates($projectId);
    }

    /**
     * @param list<string>|null $options
     * @return list<array{id: int, name: string, fieldType: string, options: list<string>, required: bool, position: int}>
     */
    public function createField(
        int              $actorId,
        int              $projectId,
        string           $name,
        ProjectFieldType $fieldType,
        ?array           $options,
        bool             $required,
    ): array {
        $this->requireVisibleProject($actorId, $projectId);
        $normalizedName = self::normalizeName($name, self::FIELD_NAME_MAX_LENGTH);

        $this->withinTransaction(function () use (
            $projectId,
            $normalizedName,
            $fieldType,
            $options,
            $required,
        ): void {
            if ($this->projectTaskFieldEntityService->findOneByName($projectId, $normalizedName) !== null) {
                throw new ProjectConflictException('A field with this name already exists in the project.');
            }
            $encodedOptions = self::encodeOptions($options, $fieldType);

            $fields = $this->projectTaskFieldEntityService->findForProject($projectId);
            $position = 1;
            foreach ($fields as $field) {
                $position = max($position, $field->getPosition() + 1);
            }

            try {
                $this->projectTaskFieldEntityService->saveAsNew(new ProjectTaskFieldEntity(
                    id: null,
                    projectId: $projectId,
                    name: $normalizedName,
                    fieldType: $fieldType,
                    options: $encodedOptions,
                    required: $required ? 1 : 0,
                    position: $position,
                ));
            } catch (PersistenceException $exception) {
                if (SqlHelper::isUniqueConstraintViolation($exception)) {
                    throw new ProjectConflictException('A field with this name already exists in the project.');
                }
                throw $exception;
            }
        });

        return $this->buildFields($projectId);
    }

    /**
     * Type and option changes must leave every stored task value valid for the
     * new definition. Incompatible stored values reject the change with a
     * conflict instead of being silently converted, orphaned, or deleted.
     *
     * @param list<string>|null $options Null keeps the existing options unless the type changes.
     * @return list<array{id: int, name: string, fieldType: string, options: list<string>, required: bool, position: int}>
     */
    public function updateField(
        int               $actorId,
        int               $projectId,
        int               $fieldId,
        ?string           $name = null,
        ?ProjectFieldType $fieldType = null,
        ?array            $options = null,
        ?bool             $required = null,
    ): array {
        $this->requireVisibleProject($actorId, $projectId);

        return $this->withinTransaction(function () use (
            $projectId,
            $fieldId,
            $name,
            $fieldType,
            $options,
            $required,
        ): array {
            $field = $this->projectTaskFieldEntityService->findOneForProject($projectId, $fieldId);
            if ($field === null) {
                throw new ProjectNotFoundException('The field does not exist in this project.');
            }

            $normalizedName = $name === null
                ? $field->getName()
                : self::normalizeName($name, self::FIELD_NAME_MAX_LENGTH);
            $duplicate = $this->projectTaskFieldEntityService->findOneByName($projectId, $normalizedName);
            if ($duplicate !== null && $duplicate->getId() !== $fieldId) {
                throw new ProjectConflictException('A field with this name already exists in the project.');
            }

            $newFieldType = $fieldType ?? $field->getFieldType();
            $encodedOptions = self::encodeOptions(
                $options ?? self::decodeOptions($field->getOptions()),
                $newFieldType,
            );
            if ($newFieldType !== $field->getFieldType() || $encodedOptions !== $field->getOptions()) {
                $this->assertStoredValuesCompatible(
                    $fieldId,
                    $newFieldType,
                    self::decodeOptions($encodedOptions),
                );
            }

            $field->setName($normalizedName);
            $field->setFieldType($newFieldType);
            $field->setOptions($encodedOptions);
            if ($required !== null) {
                $field->setRequired($required ? 1 : 0);
            }
            $this->projectTaskFieldEntityService->update($field);

            return $this->buildFields($projectId);
        });
    }

    /** @param list<string> $options */
    private function assertStoredValuesCompatible(
        int              $fieldId,
        ProjectFieldType $fieldType,
        array            $options,
    ): void {
        $invalidCount = 0;
        foreach ($this->taskFieldValueEntityService->findForField($fieldId) as $storedValue) {
            if (!ProjectFieldValueRules::isValidStoredValue(
                $fieldType,
                $storedValue->getValue(),
                $options,
            )) {
                $invalidCount++;
            }
        }
        if ($invalidCount > 0) {
            throw new ProjectConflictException(
                $invalidCount === 1
                    ? '1 stored task value is not valid for the new field definition.'
                    : $invalidCount . ' stored task values are not valid for the new field definition.',
            );
        }
    }

    /**
     * @return list<array{id: int, name: string, fieldType: string, options: list<string>, required: bool, position: int}>
     */
    public function removeField(int $actorId, int $projectId, int $fieldId): array
    {
        $this->requireVisibleProject($actorId, $projectId);

        if ($this->projectTaskFieldEntityService->findOneForProject($projectId, $fieldId) === null) {
            throw new ProjectNotFoundException('The field does not exist in this project.');
        }

        $this->withinTransaction(function () use ($fieldId, $projectId): void {
            // Do not rely solely on the FK cascade: PHPUnit's in-memory PDO keeps
            // foreign-key enforcement off, and field values must always be removed.
            $this->taskFieldValueEntityService->deleteForField($fieldId);
            $this->projectTaskFieldEntityService->deleteOneForProject($projectId, $fieldId);
        });

        return $this->buildFields($projectId);
    }

    /**
     * @param array<int|string, mixed>|null $fieldValues Custom field ID => filter value.
     * @return array{
     *     project: array<string, mixed>,
     *     states: list<array{id: int, name: string, kind: string, position: int}>,
     *     columns: list<array{
     *         state: array{id: int, name: string, kind: string, position: int},
     *         tasks: list<array{id: int, title: string, priority: int, projectIdValue: string, stateId: int, created: string, hiddenDependencyCount: int, hasUnresolvedDecision: bool}>,
     *         total: int,
     *         hasMore: bool
     *     }>
     * }|null
     */
    public function getBoard(
        int     $actorId,
        int     $projectId,
        int     $doneLimit = self::DEFAULT_DONE_LIMIT,
        int     $doneOffset = 0,
        ?string $query = null,
        ?array  $fieldValues = null,
    ): ?array {
        if ($doneLimit < 1 || $doneLimit > self::MAX_DONE_LIMIT) {
            throw new BadRequestException('The done limit must be between 1 and ' . self::MAX_DONE_LIMIT . '.');
        }
        if ($doneOffset < 0) {
            throw new BadRequestException('The done offset cannot be negative.');
        }

        $project = $this->findVisibleProject($actorId, $projectId);
        if ($project === null) {
            return null;
        }

        $searchQuery = self::normalizeBoardQuery($query);
        $fieldFilters = $this->projectTaskFieldFilterService->normalize($projectId, $fieldValues);
        $states = $this->projectStateEntityService->findForProject($projectId);
        $columns = [];
        foreach ($states as $state) {
            $stateId = self::requireStateId($state);
            $total = $this->projectTaskEntityService->countForProjectStateFiltered(
                $projectId,
                $stateId,
                $searchQuery,
                $fieldFilters,
            );
            // Done and Rejected are archives: they select the most recently
            // state-changed tasks and share the doneLimit/doneOffset paging
            // parameters. Every other column returns all matching tasks.
            $isPaginated = $state->getKind()->isBoardPaginated();
            $memberships = $isPaginated
                ? $this->projectTaskEntityService->findForProjectStateFiltered(
                    $projectId,
                    $stateId,
                    $searchQuery,
                    $fieldFilters,
                    $doneLimit,
                    $doneOffset,
                )
                : $this->projectTaskEntityService->findForProjectStateFiltered(
                    $projectId,
                    $stateId,
                    $searchQuery,
                    $fieldFilters,
                );
            $tasks = $this->buildBoardTasks($memberships);
            if (!$isPaginated) {
                usort($tasks, static fn(array $left, array $right): int =>
                    ($left['priority'] <=> $right['priority']) ?: ($left['id'] <=> $right['id']));
            }

            $columns[] = [
                'state' => $this->buildState($state),
                'tasks' => $tasks,
                'total' => $total,
                'hasMore' => $isPaginated && $doneOffset + count($tasks) < $total,
            ];
        }

        $returnedTaskIds = [];
        foreach ($columns as $column) {
            foreach ($column['tasks'] as $task) {
                $returnedTaskIds[] = $task['id'];
            }
        }
        $unresolvedTaskIds = array_fill_keys(
            $this->taskCommentEntityService->findTaskIdsWithUnresolvedDecisions($returnedTaskIds),
            true,
        );
        $hiddenDependencyCounts = $this->taskService->countHiddenDependencies($actorId, $returnedTaskIds);
        foreach ($columns as $columnIndex => $column) {
            foreach ($column['tasks'] as $taskIndex => $task) {
                $columns[$columnIndex]['tasks'][$taskIndex]['hiddenDependencyCount'] =
                    $hiddenDependencyCounts[$task['id']] ?? 0;
                $columns[$columnIndex]['tasks'][$taskIndex]['hasUnresolvedDecision'] =
                    isset($unresolvedTaskIds[$task['id']]);
            }
        }

        $summary = $this->buildSummary($project, $actorId);
        $summary['fields'] = $this->buildFields($projectId);

        return [
            'project' => $summary,
            'states' => array_map($this->buildState(...), $states),
            'columns' => $columns,
        ];
    }

    private function findVisibleProject(int $actorId, int $projectId): ?ProjectEntity
    {
        if ($projectId < 1) {
            return null;
        }
        $project = $this->projectEntityService->findOneById($projectId);
        if ($project === null) {
            return null;
        }
        if (!$this->projectAccessService->isVisible($project, $actorId)) {
            throw new ProjectForbiddenException('The project is not visible to this user.');
        }

        return $project;
    }

    private function requireVisibleProject(int $actorId, int $projectId): ProjectEntity
    {
        return $this->findVisibleProject($actorId, $projectId)
            ?? throw new ProjectNotFoundException('The project does not exist.');
    }

    /**
     * @return array{project: array<string, mixed>, isOwner: bool}
     */
    private function buildDetail(ProjectEntity $project, int $actorId): array
    {
        $projectId = self::requireProjectId($project);
        $owner = $this->projectAccessService->userById($project->getOwnerId());

        $members = [];
        foreach ($this->projectAccessService->memberUsers($project) as $member) {
            $memberId = $member->getId();
            if ($memberId === null || $memberId === $project->getOwnerId()) {
                continue;
            }
            $members[] = [
                'id' => $memberId,
                'displayName' => $member->getDisplayName(),
            ];
        }

        return [
            'project' => [
                'id' => $projectId,
                'name' => $project->getName(),
                'slug' => $project->getSlug(),
                'taskShort' => $project->getTaskShort(),
                'owner' => [
                    'id' => $project->getOwnerId(),
                    'displayName' => $owner?->getDisplayName() ?? '',
                ],
                'created' => $project->getCreated()->format(DateTimeFormat::SQL),
                'states' => $this->buildStates($projectId),
                'fields' => $this->buildFields($projectId),
                'members' => $members,
            ],
            'isOwner' => $project->getOwnerId() === $actorId,
        ];
    }

    /** @return array{id: int, name: string, slug: string, taskShort: string, ownerId: int, isOwner: bool} */
    private function buildSummary(ProjectEntity $project, int $actorId): array
    {
        return [
            'id' => self::requireProjectId($project),
            'name' => $project->getName(),
            'slug' => $project->getSlug(),
            'taskShort' => $project->getTaskShort(),
            'ownerId' => $project->getOwnerId(),
            'isOwner' => $project->getOwnerId() === $actorId,
        ];
    }

    /** @return list<array{id: int, name: string, kind: string, position: int}> */
    private function buildStates(int $projectId): array
    {
        return $this->projectStateEntityService->findForProject($projectId)
            |> array_map($this->buildState(...), ?);
    }

    /** @return array{id: int, name: string, kind: string, position: int} */
    private function buildState(ProjectStateEntity $state): array
    {
        return [
            'id' => self::requireStateId($state),
            'name' => $state->getName(),
            'kind' => $state->getKind()->value,
            'position' => $state->getPosition(),
        ];
    }

    /**
     * @return list<array{id: int, name: string, fieldType: string, options: list<string>, required: bool, position: int}>
     */
    private function buildFields(int $projectId): array
    {
        return array_map(
            static fn(ProjectTaskFieldEntity $field): array => [
                'id' => $field->getId() ?? throw new InvalidStateException('Field ID must be set.'),
                'name' => $field->getName(),
                'fieldType' => $field->getFieldType()->value,
                'options' => self::decodeOptions($field->getOptions()),
                'required' => $field->getRequired() === 1,
                'position' => $field->getPosition(),
            ],
            $this->projectTaskFieldEntityService->findForProject($projectId),
        );
    }

    /**
     * @param list<ProjectTaskEntity> $memberships
     * @return list<array{id: int, title: string, priority: int, projectIdValue: string, stateId: int, created: string}>
     */
    private function buildBoardTasks(array $memberships): array
    {
        $tasks = $this->taskEntityService->findByIds(array_map(
            static fn(ProjectTaskEntity $membership): int => $membership->getTaskId(),
            $memberships,
        ));

        $result = [];
        foreach ($memberships as $membership) {
            $task = $tasks[$membership->getTaskId()] ?? null;
            if (!$task instanceof TaskEntity || $task->getId() === null) {
                continue;
            }
            $result[] = [
                'id' => $task->getId(),
                'title' => $task->getTitle(),
                'priority' => $task->getPriority(),
                'projectIdValue' => $membership->getProjectIdValue(),
                'stateId' => $membership->getStateId(),
                'created' => $task->getCreated()->format(DateTimeFormat::SQL),
            ];
        }

        return $result;
    }

    private static function normalizeBoardQuery(?string $query): ?string
    {
        if ($query === null) {
            return null;
        }
        $normalized = mb_trim($query);
        if ($normalized === '') {
            return null;
        }
        if (mb_strlen($normalized) > self::BOARD_QUERY_MAX_LENGTH) {
            throw new BadRequestException(
                'The board search must contain at most ' . self::BOARD_QUERY_MAX_LENGTH . ' characters.'
            );
        }

        return $normalized;
    }

    /** @return list<array{0: string, 1: ProjectStateKind}> */
    private static function defaultStates(): array
    {
        return [
            ['Refinement', ProjectStateKind::CUSTOM],
            ['TODO', ProjectStateKind::TODO],
            ['WIP', ProjectStateKind::WIP],
            ['QA', ProjectStateKind::CUSTOM],
            ['Done', ProjectStateKind::DONE],
            ['Rejected', ProjectStateKind::REJECTED],
        ];
    }

    private static function normalizeName(string $name, int $maxLength): string
    {
        if (!mb_check_encoding($name, 'UTF-8')) {
            throw new BadRequestException('Name must be valid UTF-8.');
        }
        $normalized = mb_trim($name);
        if ($normalized === '' || mb_strlen($normalized) > $maxLength) {
            throw new BadRequestException("Name must contain between 1 and $maxLength characters.");
        }

        return $normalized;
    }

    private static function normalizeSlug(string $slug): string
    {
        if (!mb_check_encoding($slug, 'UTF-8')) {
            throw new BadRequestException(
                'Slug must contain lowercase letters, digits and single hyphens (at most '
                . self::SLUG_MAX_LENGTH . ' characters).'
            );
        }
        $normalized = $slug
            |> mb_trim(...)
            |> mb_strtolower(?, 'UTF-8');
        if ($normalized === ''
            || mb_strlen($normalized) > self::SLUG_MAX_LENGTH
            || preg_match(self::SLUG_PATTERN, $normalized) !== 1
        ) {
            throw new BadRequestException(
                'Slug must contain lowercase letters, digits and single hyphens (at most '
                . self::SLUG_MAX_LENGTH . ' characters).'
            );
        }

        return $normalized;
    }

    private static function normalizeTaskShort(string $taskShort): string
    {
        if (!mb_check_encoding($taskShort, 'UTF-8')) {
            throw new BadRequestException(
                'Task short must start with a letter and contain at most '
                . self::TASK_SHORT_MAX_LENGTH . ' letters or digits.'
            );
        }
        $normalized = $taskShort
            |> mb_trim(...)
            |> mb_strtoupper(?, 'UTF-8');
        if (preg_match(self::TASK_SHORT_PATTERN, $normalized) !== 1) {
            throw new BadRequestException(
                'Task short must start with a letter and contain at most '
                . self::TASK_SHORT_MAX_LENGTH . ' letters or digits.'
            );
        }

        return $normalized;
    }

    /**
     * @param list<string>|null $options
     */
    private static function encodeOptions(?array $options, ProjectFieldType $fieldType): ?string
    {
        if ($fieldType !== ProjectFieldType::SELECT) {
            return null;
        }

        $normalized = [];
        foreach ($options ?? [] as $option) {
            if (!is_string($option) || !mb_check_encoding($option, 'UTF-8')) {
                throw new BadRequestException('Select options must be valid UTF-8 strings.');
            }
            $option = mb_trim($option);
            if ($option === '' || mb_strlen($option) > self::FIELD_OPTION_MAX_LENGTH) {
                throw new BadRequestException(
                    'Select options must contain between 1 and ' . self::FIELD_OPTION_MAX_LENGTH . ' characters.'
                );
            }
            if (!in_array($option, $normalized, true)) {
                $normalized[] = $option;
            }
        }
        if ($normalized === []) {
            throw new BadRequestException('Select fields need at least one option.');
        }

        return json_encode($normalized, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function decodeOptions(?string $options): array
    {
        if ($options === null || $options === '') {
            return [];
        }
        $decoded = json_decode($options, true);

        return is_array($decoded)
            ? $decoded
                |> array_filter(?, is_string(...))
                |> array_values(...)
            : [];
    }

    private static function projectCreateConflictMessage(PersistenceException $exception): string
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            if (str_contains($message, 'project.task_short')
                || str_contains($message, 'idx_project_task_short')
            ) {
                return 'A project with this task short already exists.';
            }
            if (str_contains($message, 'project.slug') || str_contains($message, 'slug')) {
                return 'A project with this slug already exists.';
            }
        }

        return 'A project with this slug or task short already exists.';
    }

    private static function isMandatoryStateKindConflict(PersistenceException $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            if (str_contains($message, 'project_state.kind')
                || str_contains($message, 'idx_project_state_mandatory_kind')
            ) {
                return true;
            }
        }
        return false;
    }

    private static function requireProjectId(ProjectEntity $project): int
    {
        return $project->getId() ?? throw new InvalidStateException('Project ID must be set.');
    }

    private static function requireStateId(ProjectStateEntity $state): int
    {
        return $state->getId() ?? throw new InvalidStateException('State ID must be set.');
    }
}

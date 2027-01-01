<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use DateTime;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Persistence\ProjectEntity;
use SmolCms\Data\Persistence\ProjectMemberEntity;
use SmolCms\Data\Persistence\ProjectStateEntity;
use SmolCms\Data\Persistence\ProjectTaskEntity;
use SmolCms\Data\Persistence\ProjectTaskFieldEntity;
use SmolCms\Data\Persistence\TaskEntity;
use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\DB\ProjectMemberEntityService;
use SmolCms\Service\DB\ProjectStateEntityService;
use SmolCms\Service\DB\ProjectTaskEntityService;
use SmolCms\Service\DB\ProjectTaskFieldEntityService;
use SmolCms\Service\DB\TaskEntityService;
use SmolCms\TestUtils\Attributes\Autowire;

/**
 * Builds the project rows the task domain depends on. The project domain's own
 * service/controller work package will provide the production creation flow.
 */
trait ProjectTaskFixtureTrait
{
    #[Autowire]
    private ProjectEntityService $fixtureProjectEntityService;

    #[Autowire]
    private ProjectStateEntityService $fixtureProjectStateEntityService;

    #[Autowire]
    private ProjectMemberEntityService $fixtureProjectMemberEntityService;

    #[Autowire]
    private ProjectTaskFieldEntityService $fixtureProjectTaskFieldEntityService;

    #[Autowire]
    private TaskEntityService $fixtureTaskEntityService;

    #[Autowire]
    private ProjectTaskEntityService $fixtureProjectTaskEntityService;

    /**
     * @return array{project: ProjectEntity, states: array<string, ProjectStateEntity>}
     */
    protected function createProjectFixture(
        int    $ownerId,
        string $taskShort,
        int    $nextTaskNumber = 1,
        string $name = '',
        bool   $withDefaultStates = true,
    ): array
    {
        $project = new ProjectEntity(
            id: null,
            name: $name === '' ? 'Project ' . bin2hex(random_bytes(4)) : $name,
            slug: 'project-' . bin2hex(random_bytes(6)),
            taskShort: $taskShort,
            ownerId: $ownerId,
            nextTaskNumber: $nextTaskNumber,
            created: new DateTime(),
        );
        $this->fixtureProjectEntityService->saveAsNew($project);
        $projectId = $project->getId();
        if ($projectId === null) {
            throw new \LogicException('Fixture project ID was not assigned.');
        }

        $states = [];
        if ($withDefaultStates) {
            $definitions = [
                ['Refinement', ProjectStateKind::CUSTOM, 0],
                ['TODO', ProjectStateKind::TODO, 1],
                ['WIP', ProjectStateKind::WIP, 2],
                ['QA', ProjectStateKind::CUSTOM, 3],
                ['Done', ProjectStateKind::DONE, 4],
                ['Rejected', ProjectStateKind::REJECTED, 5],
            ];
            foreach ($definitions as [$stateName, $kind, $position]) {
                $state = new ProjectStateEntity(
                    id: null,
                    projectId: $projectId,
                    name: $stateName,
                    kind: $kind,
                    position: $position,
                );
                $this->fixtureProjectStateEntityService->saveAsNew($state);
                $states[$stateName] = $state;
            }
        }

        return ['project' => $project, 'states' => $states];
    }

    protected function addProjectMemberFixture(int $projectId, int $userId): void
    {
        $this->fixtureProjectMemberEntityService->saveAsNew(new ProjectMemberEntity(
            id: null,
            projectId: $projectId,
            userId: $userId,
            added: new DateTime(),
        ));
    }

    /**
     * @param list<string>|null $options
     */
    protected function createTaskFieldFixture(
        int              $projectId,
        string           $name,
        ProjectFieldType $fieldType,
        ?array           $options = null,
        bool             $required = false,
        int              $position = 0,
    ): ProjectTaskFieldEntity
    {
        $field = new ProjectTaskFieldEntity(
            id: null,
            projectId: $projectId,
            name: $name,
            fieldType: $fieldType,
            options: $options === null ? null : json_encode($options, JSON_THROW_ON_ERROR),
            required: $required ? 1 : 0,
            position: $position,
        );
        $this->fixtureProjectTaskFieldEntityService->saveAsNew($field);

        return $field;
    }

    protected function createTaskFixture(string $title, int $priority): TaskEntity
    {
        $now = new DateTime();
        $task = new TaskEntity(
            id: null,
            title: $title,
            description: '',
            priority: $priority,
            created: $now,
            updated: $now,
            revision: 1,
        );
        $this->fixtureTaskEntityService->saveAsNew($task);

        return $task;
    }

    protected function addTaskToProjectFixture(
        int $projectId,
        ?int $taskId,
        int $stateId,
        string $projectIdValue,
        ?DateTime $stateChangedAt = null,
    ): ProjectTaskEntity {
        $now = new DateTime();
        $membership = new ProjectTaskEntity(
            id: null,
            projectId: $projectId,
            taskId: IdTestUtils::requireId($taskId),
            stateId: $stateId,
            projectIdValue: $projectIdValue,
            sequence: (int)substr($projectIdValue, strrpos($projectIdValue, '-') + 1),
            added: $now,
            stateChangedAt: $stateChangedAt ?? $now,
        );
        $this->fixtureProjectTaskEntityService->saveAsNew($membership);

        return $membership;
    }

    /** @param list<array{id: int, name: string, kind: string, position: int}> $states */
    protected static function stateIds(array $states): array
    {
        $ids = [];
        foreach ($states as $state) {
            $ids[$state['name']] = $state['id'];
        }

        return $ids;
    }
}

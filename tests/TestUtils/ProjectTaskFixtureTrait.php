<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use DateTime;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Persistence\ProjectEntity;
use SmolCms\Data\Persistence\ProjectMemberEntity;
use SmolCms\Data\Persistence\ProjectStateEntity;
use SmolCms\Data\Persistence\ProjectTaskFieldEntity;
use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\DB\ProjectMemberEntityService;
use SmolCms\Service\DB\ProjectStateEntityService;
use SmolCms\Service\DB\ProjectTaskFieldEntityService;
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

    /**
     * @return array{project: ProjectEntity, states: array<string, ProjectStateEntity>}
     */
    protected function createProjectFixture(
        int    $ownerId,
        string $taskShort,
        int    $nextTaskNumber = 1,
        string $name = '',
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
}

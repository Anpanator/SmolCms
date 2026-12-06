<?php
declare(strict_types=1);

namespace SmolCms\Service\Project;

use SmolCms\Data\Persistence\ProjectEntity;
use SmolCms\Data\Persistence\ProjectMemberEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\DB\ProjectMemberEntityService;
use SmolCms\Service\DB\UserService;

/**
 * Resolves the owner/member visibility rules shared by the project and task
 * domains. There is no further permission system: every visible member may use
 * every project operation except ownership transfer.
 */
readonly class ProjectAccessService
{
    public function __construct(
        private ProjectEntityService       $projectEntityService,
        private ProjectMemberEntityService $projectMemberEntityService,
        private UserService                $userService,
    )
    {
    }

    public function findVisibleProject(int $projectId, int $userId): ?ProjectEntity
    {
        $project = $this->projectEntityService->findOneById($projectId);
        if ($project === null || !$this->isVisible($project, $userId)) {
            return null;
        }
        return $project;
    }

    public function isVisible(ProjectEntity $project, int $userId): bool
    {
        return $project->getOwnerId() === $userId
            || $this->projectMemberEntityService->findOne($this->requireId($project), $userId) !== null;
    }

    public function isOwner(ProjectEntity $project, int $userId): bool
    {
        return $project->getOwnerId() === $userId;
    }

    /**
     * @return array{owned: list<ProjectEntity>, assigned: list<ProjectEntity>}
     */
    public function listVisibleProjects(int $userId): array
    {
        $owned = $this->projectEntityService->findAllOwnedBy($userId);
        $ownedIds = [];
        foreach ($owned as $project) {
            $ownedIds[$this->requireId($project)] = true;
        }

        $assigned = [];
        foreach ($this->projectEntityService->findByIds(
            $this->projectMemberEntityService->findProjectIdsForUser($userId),
        ) as $project) {
            $projectId = $this->requireId($project);
            if (!isset($ownedIds[$projectId])) {
                $assigned[] = $project;
            }
        }
        usort(
            $assigned,
            static fn(ProjectEntity $a, ProjectEntity $b): int => strcasecmp($a->getName(), $b->getName()),
        );

        return ['owned' => $owned, 'assigned' => $assigned];
    }

    /** @return list<int> */
    public function memberIds(ProjectEntity $project): array
    {
        return array_map(
            static fn(ProjectMemberEntity $member): int => $member->getUserId(),
            $this->projectMemberEntityService->findForProject($this->requireId($project)),
        );
    }

    /** @return array<int, UserEntity> Keyed by user ID, assignment order. */
    public function memberUsers(ProjectEntity $project): array
    {
        $members = $this->userService->findByIds($this->memberIds($project));
        $ordered = [];
        foreach ($this->projectMemberEntityService->findForProject($this->requireId($project)) as $member) {
            $user = $members[$member->getUserId()] ?? null;
            if ($user !== null) {
                $ordered[$member->getUserId()] = $user;
            }
        }
        return $ordered;
    }

    public function userById(int $userId): ?UserEntity
    {
        return $this->userService->findOneById($userId);
    }

    public function requireId(ProjectEntity $project): int
    {
        return $project->getId() ?? throw new \LogicException('Project ID must be set.');
    }
}

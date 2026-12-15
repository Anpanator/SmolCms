<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Data\Persistence\ProjectMemberEntity;

readonly class ProjectMemberEntityService extends EntityService
{
    /** @return list<ProjectMemberEntity> */
    public function findForProject(int $projectId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectMemberEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->withParameters(['project_id' => $projectId])
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    /** @return list<int> */
    public function findProjectIdsForUser(int $userId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectMemberEntity::class)
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters(['user_id' => $userId])
            ->orderByColumn('id');
        return ($this->execute($criteria) ?? [])
            |> array_map(static fn(ProjectMemberEntity $member): ?int => $member->getProjectId(), ?)
            |> array_filter(...)
            |> array_values(...);
    }

    public function findOne(int $projectId, int $userId): ?ProjectMemberEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectMemberEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters(['project_id' => $projectId, 'user_id' => $userId])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    public function deleteForProjectAndUser(int $projectId, int $userId): bool
    {
        $member = $this->findOne($projectId, $userId);
        if ($member === null) {
            return false;
        }
        $this->deleteById($member->getId());
        return true;
    }

    public function deleteForProject(int $projectId): void
    {
        $criteria = new QueryCriteria();
        $criteria->delete(ProjectMemberEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->withParameters(['project_id' => $projectId]);
        $this->execute($criteria);
    }

    private function deleteById(?int $id): void
    {
        if ($id === null) {
            return;
        }
        $criteria = new QueryCriteria();
        $criteria->delete(ProjectMemberEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id]);
        $this->execute($criteria);
    }
}

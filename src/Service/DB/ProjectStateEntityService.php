<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Persistence\ProjectStateEntity;

readonly class ProjectStateEntityService extends EntityService
{
    /** @return list<ProjectStateEntity> */
    public function findForProject(int $projectId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectStateEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->withParameters(['project_id' => $projectId])
            ->orderByColumn('position')
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    public function findOneForProject(int $projectId, int $stateId): ?ProjectStateEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectStateEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->withParameters(['id' => $stateId, 'project_id' => $projectId])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    public function findOneByKind(int $projectId, ProjectStateKind $kind): ?ProjectStateEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectStateEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->andWhereColumn('kind', QueryCriteria::OPERATOR_EQUALS, 'kind')
            ->withParameters(['project_id' => $projectId, 'kind' => $kind->value])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    public function findOneByName(int $projectId, string $name): ?ProjectStateEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectStateEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->andWhereColumn('name', QueryCriteria::OPERATOR_EQUALS, 'name')
            ->withParameters(['project_id' => $projectId, 'name' => $name])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    /**
     * @param list<int> $ids
     * @return array<int, ProjectStateEntity> Keyed by state ID.
     */
    public function findByIds(array $ids): array
    {
        return $this->findEntitiesByIds(ProjectStateEntity::class, $ids);
    }

    public function deleteForProject(int $projectId): void
    {
        $criteria = new QueryCriteria();
        $criteria->delete(ProjectStateEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->withParameters(['project_id' => $projectId]);
        $this->execute($criteria);
    }

    public function deleteOneForProject(int $projectId, int $stateId): bool
    {
        if ($this->findOneForProject($projectId, $stateId) === null) {
            return false;
        }
        $criteria = new QueryCriteria();
        $criteria->delete(ProjectStateEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->withParameters(['id' => $stateId, 'project_id' => $projectId]);
        $this->execute($criteria);
        return true;
    }
}

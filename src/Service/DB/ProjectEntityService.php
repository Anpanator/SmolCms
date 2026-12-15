<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Data\Persistence\ProjectEntity;

readonly class ProjectEntityService extends EntityService
{
    public function findOneById(int $id): ?ProjectEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    public function findOneBySlug(string $slug): ?ProjectEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectEntity::class)
            ->andWhereColumn('slug', QueryCriteria::OPERATOR_EQUALS, 'slug')
            ->withParameters(['slug' => $slug])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    /** @return list<ProjectEntity> */
    public function findAllOwnedBy(int $ownerId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectEntity::class)
            ->andWhereColumn('owner_id', QueryCriteria::OPERATOR_EQUALS, 'owner_id')
            ->withParameters(['owner_id' => $ownerId])
            ->orderByRaw('name COLLATE NOCASE');
        return $this->execute($criteria) ?? [];
    }

    /**
     * @param list<int> $ids
     * @return array<int, ProjectEntity> Keyed by project ID.
     */
    public function findByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $parameters = [];
        $placeholders = [];
        foreach ($ids |> array_unique(...) |> array_values(...) as $index => $id) {
            $name = 'project_id_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $id;
        }
        $criteria = new QueryCriteria();
        $criteria->select(ProjectEntity::class)
            ->andWhereRaw('id IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters);
        $result = [];
        foreach ($this->execute($criteria) ?? [] as $project) {
            $id = $project->getId();
            if ($id !== null) {
                $result[$id] = $project;
            }
        }
        return $result;
    }
}

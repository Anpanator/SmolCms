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

    /**
     * Changes only the owner column, and only while the expected owner is still
     * current. The caller checks the affected-row result and rolls back any
     * membership changes if another writer won the race.
     */
    public function transferOwner(int $projectId, int $expectedOwnerId, int $newOwnerId): bool
    {
        $criteria = new QueryCriteria();
        $criteria->update(ProjectEntity::class)
            ->updateFields(['owner_id'])
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('owner_id', QueryCriteria::OPERATOR_EQUALS, 'expected_owner_id')
            ->withParameters([
                'id' => $projectId,
                'expected_owner_id' => $expectedOwnerId,
                'owner_id' => $newOwnerId,
            ]);
        $statement = $this->prepare($criteria);
        $statement->execute();

        return $statement->rowCount() > 0;
    }

    /**
     * Renames a project without writing any other project column. The expected
     * name provides an optimistic check for callers that loaded the row earlier.
     */
    public function updateName(int $projectId, string $expectedName, string $newName): bool
    {
        $criteria = new QueryCriteria();
        $criteria->update(ProjectEntity::class)
            ->updateFields(['name'])
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('name', QueryCriteria::OPERATOR_EQUALS, 'expected_name')
            ->withParameters([
                'id' => $projectId,
                'expected_name' => $expectedName,
                'name' => $newName,
            ]);
        $statement = $this->prepare($criteria);
        $statement->execute();

        return $statement->rowCount() > 0;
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

    public function findOneByTaskShort(string $taskShort): ?ProjectEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectEntity::class)
            // The forward migration cannot change an existing column's
            // collation, so make the lookup explicitly case-insensitive too.
            ->andWhereRaw('task_short COLLATE NOCASE = :task_short')
            ->withParameters(['task_short' => $taskShort])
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

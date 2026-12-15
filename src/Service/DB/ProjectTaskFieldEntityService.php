<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Data\Persistence\ProjectTaskFieldEntity;

readonly class ProjectTaskFieldEntityService extends EntityService
{
    /** @return list<ProjectTaskFieldEntity> */
    public function findForProject(int $projectId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskFieldEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->withParameters(['project_id' => $projectId])
            ->orderByColumn('position')
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    /**
     * @param list<int> $projectIds
     * @return list<ProjectTaskFieldEntity>
     */
    public function findForProjects(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $parameters = [];
        $placeholders = [];
        foreach ($projectIds |> array_unique(...) |> array_values(...) as $index => $projectId) {
            $name = 'field_project_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $projectId;
        }
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskFieldEntity::class)
            ->andWhereRaw('project_id IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters)
            ->orderByColumn('project_id')
            ->orderByColumn('position')
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    public function findOneForProject(int $projectId, int $fieldId): ?ProjectTaskFieldEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskFieldEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->withParameters(['id' => $fieldId, 'project_id' => $projectId])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    public function findOneByName(int $projectId, string $name): ?ProjectTaskFieldEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskFieldEntity::class)
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->andWhereColumn('name', QueryCriteria::OPERATOR_EQUALS, 'name')
            ->withParameters(['project_id' => $projectId, 'name' => $name])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    public function deleteOneForProject(int $projectId, int $fieldId): bool
    {
        if ($this->findOneForProject($projectId, $fieldId) === null) {
            return false;
        }
        $criteria = new QueryCriteria();
        $criteria->delete(ProjectTaskFieldEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('project_id', QueryCriteria::OPERATOR_EQUALS, 'project_id')
            ->withParameters(['id' => $fieldId, 'project_id' => $projectId]);
        $this->execute($criteria);
        return true;
    }

    /**
     * @param list<int> $fieldIds
     * @return array<int, ProjectTaskFieldEntity> Keyed by field ID.
     */
    public function findByIds(array $fieldIds): array
    {
        if ($fieldIds === []) {
            return [];
        }
        $parameters = [];
        $placeholders = [];
        foreach ($fieldIds |> array_unique(...) |> array_values(...) as $index => $fieldId) {
            $name = 'field_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $fieldId;
        }
        $criteria = new QueryCriteria();
        $criteria->select(ProjectTaskFieldEntity::class)
            ->andWhereRaw('id IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters);
        $result = [];
        foreach ($this->execute($criteria) ?? [] as $field) {
            $id = $field->getId();
            if ($id !== null) {
                $result[$id] = $field;
            }
        }
        return $result;
    }
}

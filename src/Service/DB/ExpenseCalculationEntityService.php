<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Data\Persistence\ExpenseCalculationEntity;

readonly class ExpenseCalculationEntityService extends EntityService
{
    public function findOneById(int $id): ?ExpenseCalculationEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ExpenseCalculationEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    public function findOneByIdAndOwnerId(int $id, int $ownerId): ?ExpenseCalculationEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ExpenseCalculationEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('owner_id', QueryCriteria::OPERATOR_EQUALS, 'owner_id')
            ->withParameters(['id' => $id, 'owner_id' => $ownerId])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    /** @return list<ExpenseCalculationEntity> */
    public function findByOwnerId(int $ownerId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ExpenseCalculationEntity::class)
            ->andWhereColumn('owner_id', QueryCriteria::OPERATOR_EQUALS, 'owner_id')
            ->withParameters(['owner_id' => $ownerId])
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    public function deleteById(int $id): bool
    {
        $criteria = new QueryCriteria();
        $criteria->delete(ExpenseCalculationEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id]);
        $statement = $this->prepare($criteria);
        $statement->execute();
        return $statement->rowCount() > 0;
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

use SmolCms\Data\Persistence\ExpenseTransactionEntity;

readonly class ExpenseTransactionEntityService extends EntityService
{
    public function findOneById(int $id): ?ExpenseTransactionEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ExpenseTransactionEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id])
            ->maxResults(1);
        $result = $this->execute($criteria);
        return $result[0] ?? null;
    }

    /** @return list<ExpenseTransactionEntity> */
    public function findByCalculationId(int $calculationId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ExpenseTransactionEntity::class)
            ->andWhereColumn('calculation_id', QueryCriteria::OPERATOR_EQUALS, 'calculation_id')
            ->withParameters(['calculation_id' => $calculationId])
            ->orderByColumn('start_date')
            ->orderByColumn('id');
        return $this->execute($criteria) ?? [];
    }

    public function deleteById(int $id): bool
    {
        $criteria = new QueryCriteria();
        $criteria->delete(ExpenseTransactionEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id]);
        $statement = $this->prepare($criteria);
        $statement->execute();
        return $statement->rowCount() > 0;
    }
}

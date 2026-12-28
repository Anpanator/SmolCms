<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTimeInterface;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Persistence\ShareLinkEntity;

readonly class ShareLinkEntityService extends EntityService
{
    public function findOneById(int $id): ?ShareLinkEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ShareLinkEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    public function findOneByPublicId(string $publicId): ?ShareLinkEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ShareLinkEntity::class)
            ->andWhereColumn('public_id', QueryCriteria::OPERATOR_EQUALS, 'public_id')
            ->withParameters(['public_id' => $publicId])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    public function findOneByIdAndOwnerId(int $id, int $ownerId): ?ShareLinkEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ShareLinkEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('owner_id', QueryCriteria::OPERATOR_EQUALS, 'owner_id')
            ->withParameters(['id' => $id, 'owner_id' => $ownerId])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    /** @return list<ShareLinkEntity> */
    public function findByOwnerId(int $ownerId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ShareLinkEntity::class)
            ->andWhereColumn('owner_id', QueryCriteria::OPERATOR_EQUALS, 'owner_id')
            ->withParameters(['owner_id' => $ownerId])
            ->orderByColumn('created_at', QueryCriteria::ORDER_DESC)
            ->orderByColumn('id', QueryCriteria::ORDER_DESC);
        return $this->execute($criteria) ?? [];
    }

    /**
     * Lists links that do not expire or expire strictly after the supplied instant.
     *
     * @return list<ShareLinkEntity>
     */
    public function findActiveByOwnerId(int $ownerId, DateTimeInterface $now): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(ShareLinkEntity::class)
            ->andWhereColumn('owner_id', QueryCriteria::OPERATOR_EQUALS, 'owner_id')
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $group->andWhereColumn('expires_at', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('expires_at', QueryCriteria::OPERATOR_GREATER_THAN, 'now');
            })
            ->withParameters([
                'owner_id' => $ownerId,
                'now' => $now->format(DateTimeFormat::SQL),
            ])
            ->orderByColumn('created_at', QueryCriteria::ORDER_DESC)
            ->orderByColumn('id', QueryCriteria::ORDER_DESC);
        return $this->execute($criteria) ?? [];
    }

    public function deleteById(int $id): bool
    {
        $criteria = new QueryCriteria();
        $criteria->delete(ShareLinkEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id]);
        $statement = $this->prepare($criteria);
        $statement->execute();
        return $statement->rowCount() > 0;
    }

    public function deleteByIdAndOwnerId(int $id, int $ownerId): bool
    {
        $criteria = new QueryCriteria();
        $criteria->delete(ShareLinkEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('owner_id', QueryCriteria::OPERATOR_EQUALS, 'owner_id')
            ->withParameters(['id' => $id, 'owner_id' => $ownerId]);
        $statement = $this->prepare($criteria);
        $statement->execute();
        return $statement->rowCount() > 0;
    }
}

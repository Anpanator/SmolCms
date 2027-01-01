<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTimeInterface;
use SensitiveParameter;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Persistence\WebAuthnAssertionClaimEntity;
use SmolCms\Data\Persistence\WebAuthnCredentialEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Exception\WebAuthnAssertionUpdateException;
use Throwable;

readonly class WebAuthnCredentialEntityService extends EntityService
{
    /** @return list<WebAuthnCredentialEntity> */
    public function findByUserId(int $userId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(WebAuthnCredentialEntity::class)
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters(['user_id' => $userId])
            ->orderByColumn('created_at', QueryCriteria::ORDER_DESC)
            ->orderByColumn('id', QueryCriteria::ORDER_DESC);
        return $this->execute($criteria) ?? [];
    }

    public function findOneByCredentialIdHash(#[SensitiveParameter] string $credentialIdHash): ?WebAuthnCredentialEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(WebAuthnCredentialEntity::class)
            ->andWhereColumn('credential_id_hash', QueryCriteria::OPERATOR_EQUALS, 'credential_id_hash')
            ->withParameters(['credential_id_hash' => $credentialIdHash])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    public function findOneByIdAndUserId(int $id, int $userId): ?WebAuthnCredentialEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(WebAuthnCredentialEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters(['id' => $id, 'user_id' => $userId])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    /**
     * Inserts a new credential unless another writer already owns its
     * credential_id_hash. Returns false for that duplicate race only.
     */
    public function saveAsNewIfUnique(WebAuthnCredentialEntity $credential): bool
    {
        try {
            $this->saveAsNew($credential);
            return true;
        } catch (PersistenceException $exception) {
            if (SqlHelper::isUniqueConstraintViolation($exception)) {
                return false;
            }
            throw $exception;
        }
    }

    /**
     * Updates only the signature counter and last-used timestamp, provided the
     * stored counter still matches the caller's expected value. When an assertion
     * hash is supplied, its single-use claim joins the same transaction. An
     * unqualified zero-to-zero update is rejected; fresh zero-counter assertions
     * must identify themselves with their hash.
     */
    public function updateSignCount(
        int $id,
        int $userId,
        int $expectedSignCount,
        int $newSignCount,
        DateTimeInterface $lastUsedAt,
        #[SensitiveParameter] ?string $assertionHash = null,
    ): bool {
        if ($expectedSignCount === 0 && $newSignCount === 0 && $assertionHash === null) {
            return false;
        }
        $ownsTransaction = !$this->pdo->inTransaction();
        try {
            return $this->withinTransaction(function () use (
                $id,
                $userId,
                $expectedSignCount,
                $newSignCount,
                $lastUsedAt,
                $assertionHash,
            ): bool {
                if ($assertionHash !== null && !$this->claimAssertion(
                    $id,
                    $userId,
                    $assertionHash,
                    $lastUsedAt,
                )) {
                    throw new WebAuthnAssertionUpdateException();
                }
                $criteria = new QueryCriteria();
                $criteria->update(WebAuthnCredentialEntity::class)
                    ->updateFields(['sign_count', 'last_used_at'])
                    ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
                    ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
                    ->andWhereColumn('sign_count', QueryCriteria::OPERATOR_EQUALS, 'expected_sign_count')
                    ->withParameters([
                        'id' => $id,
                        'user_id' => $userId,
                        'expected_sign_count' => $expectedSignCount,
                        'sign_count' => $newSignCount,
                        'last_used_at' => $lastUsedAt->format(DateTimeFormat::SQL),
                    ]);
                $statement = $this->prepare($criteria);
                $statement->execute();
                $updated = $statement->rowCount() > 0;
                if (!$updated && $assertionHash !== null) {
                    throw new WebAuthnAssertionUpdateException();
                }
                return $updated;
            });
        } catch (WebAuthnAssertionUpdateException $exception) {
            if (!$ownsTransaction) {
                throw $exception;
            }
            return false;
        }
    }

    /**
     * Claims a signed assertion once for its credential. The INSERT ... SELECT
     * also rechecks credential ownership while the claim is being written.
     */
    public function claimAssertion(
        int $credentialId,
        int $userId,
        #[SensitiveParameter] string $assertionHash,
        DateTimeInterface $claimedAt,
    ): bool {
        $criteria = new QueryCriteria();
        $criteria->insertSelect(
            WebAuthnAssertionClaimEntity::class,
            ['credential_id', 'assertion_hash', 'claimed_at'],
            WebAuthnCredentialEntity::class,
        )
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'credential_id')
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters([
                'credential_id' => $credentialId,
                'assertion_hash' => $assertionHash,
                'claimed_at' => $claimedAt->format(DateTimeFormat::SQL),
                'user_id' => $userId,
            ]);
        try {
            $statement = $this->prepare($criteria);
            $statement->execute();
        } catch (Throwable $exception) {
            if (SqlHelper::isUniqueConstraintViolation($exception)) {
                return false;
            }
            throw $exception;
        }
        return $statement->rowCount() === 1;
    }

    public function deleteByIdAndUserId(int $id, int $userId): bool
    {
        $criteria = new QueryCriteria();
        $criteria->delete(WebAuthnCredentialEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters(['id' => $id, 'user_id' => $userId]);
        $statement = $this->prepare($criteria);
        $statement->execute();
        return $statement->rowCount() > 0;
    }

    public function deleteAllByUserId(int $userId): int
    {
        $criteria = new QueryCriteria();
        $criteria->delete(WebAuthnCredentialEntity::class)
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters(['user_id' => $userId]);
        $statement = $this->prepare($criteria);
        $statement->execute();
        return $statement->rowCount();
    }

    public function countByUserId(int $userId): int
    {
        $criteria = new QueryCriteria();
        $criteria->select(WebAuthnCredentialEntity::class)
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters(['user_id' => $userId]);
        return $this->countResults($criteria);
    }

    public function hasByUserId(int $userId): bool
    {
        $criteria = new QueryCriteria();
        $criteria->select(WebAuthnCredentialEntity::class)
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters(['user_id' => $userId])
            ->maxResults(1);
        return ($this->execute($criteria) ?? []) !== [];
    }
}

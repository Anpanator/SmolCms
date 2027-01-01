<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTime;
use InvalidArgumentException;
use PDO;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Persistence\RateLimitEntity;
use SmolCms\Service\Core\CaseConverter;

/**
 * Database-backed rate limiting shared by every PHP worker and container.
 *
 * Counters live in the rate_limit table so a limit survives process restarts
 * and is not multiplied by the number of php-fpm workers. All operations run in
 * a transaction and the counter update is a single SQLite upsert, so concurrent
 * requests cannot lose an increment. When callers request it, the related audit
 * entry is written in that same transaction.
 */
readonly class RateLimitService extends EntityService
{

    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private AuditLogService $auditLogService,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /**
     * Returns the number of seconds until the key may be used again, or null
     * when the key is not currently blocked.
     */
    public function getRetryAfterSeconds(string $rateKey): ?int
    {
        $entity = $this->findOneByKey($rateKey);
        $blockedUntil = $entity?->getBlockedUntil();
        if ($blockedUntil === null) {
            return null;
        }

        $retryAfter = $blockedUntil->getTimestamp() - time();
        return $retryAfter > 0 ? $retryAfter : null;
    }

    /** Returns the current window counter, or zero when the key has no row. */
    public function getCounter(string $rateKey): int
    {
        return $this->findOneByKey($rateKey)?->getCounter() ?? 0;
    }

    /**
     * Records one failed attempt. When the window counter reaches maxFailures the
     * key is blocked for baseCooldownSeconds; each further failure doubles the
     * cooldown up to maxCooldownSeconds. Counters survive an expired block, so
     * repeated lockouts escalate instead of restarting at the base cooldown.
     */
    public function recordFailure(
        string $rateKey,
        int    $maxFailures,
        int    $windowSeconds,
        int    $baseCooldownSeconds,
        int    $maxCooldownSeconds,
    ): void
    {
        self::assertPositiveSettings([
            'maxFailures' => $maxFailures,
            'windowSeconds' => $windowSeconds,
            'baseCooldownSeconds' => $baseCooldownSeconds,
            'maxCooldownSeconds' => $maxCooldownSeconds,
        ]);

        $this->withinTransaction(function () use (
            $rateKey,
            $maxFailures,
            $windowSeconds,
            $baseCooldownSeconds,
            $maxCooldownSeconds,
        ): void {
            $this->recordFailureWithinTransaction(
                $rateKey,
                $maxFailures,
                $windowSeconds,
                $baseCooldownSeconds,
                $maxCooldownSeconds,
            );
        });
    }

    /**
     * Records the same failed attempt under every login rate-limit key and writes
     * the LOGIN_FAILED audit entry in the same transaction.
     *
     * @param list<string> $rateKeys
     */
    public function recordLoginFailures(
        array $rateKeys,
        int $maxFailures,
        int $windowSeconds,
        int $baseCooldownSeconds,
        int $maxCooldownSeconds,
        ?int $auditUserId,
        string $loginName,
        ?string $clientAddress,
    ): void
    {
        $this->recordFailures(
            $rateKeys,
            $maxFailures,
            $windowSeconds,
            $baseCooldownSeconds,
            $maxCooldownSeconds,
            $auditUserId,
            self::loginAuditContext($loginName, $clientAddress),
        );
    }

    /**
     * Returns the longest active login block and records the RATE_LIMITED audit
     * entry when the attempt is rejected. The name reflects the write side effect.
     */
    public function recordLoginRateLimitIfBlocked(
        array $rateKeys,
        string $loginName,
        ?string $clientAddress,
    ): ?int {
        return $this->recordRateLimitIfBlocked(
            $rateKeys,
            null,
            self::loginAuditContext($loginName, $clientAddress),
        );
    }

    /**
     * Records one failed re-authentication attempt under every reauth
     * rate-limit key and writes the LOGIN_FAILED audit entry with endpoint=reauth
     * in the same transaction.
     *
     * @param list<string> $rateKeys
     */
    public function recordReauthFailures(
        array $rateKeys,
        int $maxFailures,
        int $windowSeconds,
        int $baseCooldownSeconds,
        int $maxCooldownSeconds,
        int $userId,
        ?string $clientAddress,
    ): void {
        $this->recordFailures(
            $rateKeys,
            $maxFailures,
            $windowSeconds,
            $baseCooldownSeconds,
            $maxCooldownSeconds,
            $userId,
            self::reauthAuditContext($userId, $clientAddress),
        );
    }

    /**
     * Returns the longest active re-authentication block and records the
     * RATE_LIMITED audit entry when the attempt is rejected.
     *
     * @param list<string> $rateKeys
     */
    public function recordReauthRateLimitIfBlocked(
        array $rateKeys,
        int $userId,
        ?string $clientAddress,
    ): ?int {
        return $this->recordRateLimitIfBlocked(
            $rateKeys,
            $userId,
            self::reauthAuditContext($userId, $clientAddress),
        );
    }

    /**
     * Atomically records one request against a fixed-window limit.
     *
     * @return int|null Seconds to wait when the key is blocked, null when the
     *                  request may proceed.
     */
    public function consume(
        string $rateKey,
        int    $maxAttempts,
        int    $windowSeconds,
        int    $cooldownSeconds,
        ?int    $auditUserId = null,
        ?string $auditEndpoint = null,
        ?string $auditClientAddress = null,
    ): ?int
    {
        self::assertPositiveSettings([
            'maxAttempts' => $maxAttempts,
            'windowSeconds' => $windowSeconds,
            'cooldownSeconds' => $cooldownSeconds,
        ]);

        return $this->withinTransaction(function () use (
            $rateKey,
            $maxAttempts,
            $windowSeconds,
            $cooldownSeconds,
            $auditUserId,
            $auditEndpoint,
            $auditClientAddress,
        ): ?int {
            $now = new DateTime();
            $windowCutoff = (clone $now)->modify("-{$windowSeconds} seconds");
            $this->incrementRequestCounter($rateKey, $now, $windowCutoff);

            $entity = $this->findOneByKey($rateKey);
            if ($entity === null) {
                return null;
            }

            $blockedRetryAfter = $this->handleActiveRateLimitBlock(
                $entity,
                $now,
                $auditUserId,
                $auditEndpoint,
                $auditClientAddress,
            );
            if ($blockedRetryAfter !== null) {
                return $blockedRetryAfter;
            }

            $limitRetryAfter = $this->handleExceededRequestLimit(
                $rateKey,
                $entity,
                $now,
                $maxAttempts,
                $windowSeconds,
                $cooldownSeconds,
                $auditUserId,
                $auditEndpoint,
                $auditClientAddress,
            );
            if ($limitRetryAfter !== null) {
                return $limitRetryAfter;
            }

            $this->clearExpiredRateLimitBlock($rateKey, $entity);
            return null;
        });
    }

    /** Clears a key after a successful action (for example a valid login). */
    public function reset(string $rateKey): void
    {
        $this->withinTransaction(function () use ($rateKey): void {
            $statement = $this->pdo->prepare('DELETE FROM rate_limit WHERE rate_key = :rate_key');
            $statement->execute(['rate_key' => $rateKey]);
        });
    }

    /**
     * @param list<string> $rateKeys
     */
    private function recordFailures(
        array $rateKeys,
        int $maxFailures,
        int $windowSeconds,
        int $baseCooldownSeconds,
        int $maxCooldownSeconds,
        ?int $auditUserId,
        string $auditContext,
    ): void {
        self::assertPositiveSettings([
            'maxFailures' => $maxFailures,
            'windowSeconds' => $windowSeconds,
            'baseCooldownSeconds' => $baseCooldownSeconds,
            'maxCooldownSeconds' => $maxCooldownSeconds,
        ]);

        $this->withinTransaction(function () use (
            $rateKeys,
            $maxFailures,
            $windowSeconds,
            $baseCooldownSeconds,
            $maxCooldownSeconds,
            $auditUserId,
            $auditContext,
        ): void {
            foreach ($rateKeys as $rateKey) {
                $this->recordFailureWithinTransaction(
                    $rateKey,
                    $maxFailures,
                    $windowSeconds,
                    $baseCooldownSeconds,
                    $maxCooldownSeconds,
                );
            }
            $this->auditLogService->record(
                $auditUserId,
                AuditActionType::LOGIN_FAILED,
                $auditContext,
            );
        });
    }

    /**
     * @param list<string> $rateKeys
     */
    private function recordRateLimitIfBlocked(
        array $rateKeys,
        ?int $auditUserId,
        string $auditContext,
    ): ?int {
        $retryAfter = null;
        foreach ($rateKeys as $rateKey) {
            $keyRetryAfter = $this->getRetryAfterSeconds($rateKey);
            if ($keyRetryAfter !== null) {
                $retryAfter = max($retryAfter ?? 0, $keyRetryAfter);
            }
        }
        if ($retryAfter === null) {
            return null;
        }

        $this->withinTransaction(function () use ($retryAfter, $auditUserId, $auditContext): void {
            $this->auditLogService->record(
                $auditUserId,
                AuditActionType::RATE_LIMITED,
                $auditContext . ';limit=login;retry_after=' . $retryAfter,
            );
        });

        return $retryAfter;
    }

    private function handleActiveRateLimitBlock(
        RateLimitEntity $entity,
        DateTime $now,
        ?int $auditUserId,
        ?string $auditEndpoint,
        ?string $auditClientAddress,
    ): ?int {
        $blockedUntil = $entity->getBlockedUntil();
        if ($blockedUntil === null || $blockedUntil <= $now) {
            return null;
        }
        $retryAfter = max(1, $blockedUntil->getTimestamp() - time());
        $this->recordEndpointRateLimited($auditUserId, $auditEndpoint, $auditClientAddress, $retryAfter);
        return $retryAfter;
    }

    private function handleExceededRequestLimit(
        string $rateKey,
        RateLimitEntity $entity,
        DateTime $now,
        int $maxAttempts,
        int $windowSeconds,
        int $cooldownSeconds,
        ?int $auditUserId,
        ?string $auditEndpoint,
        ?string $auditClientAddress,
    ): ?int {
        if ($entity->getCounter() <= $maxAttempts) {
            return null;
        }
        $blockedUntil = (clone $now)->modify("+{$cooldownSeconds} seconds");
        $this->updateBlockedUntil($rateKey, $blockedUntil);
        $this->deleteStaleEntries($rateKey, $now, $windowSeconds);
        $this->recordEndpointRateLimited(
            $auditUserId,
            $auditEndpoint,
            $auditClientAddress,
            $cooldownSeconds,
        );
        return $cooldownSeconds;
    }

    private function clearExpiredRateLimitBlock(string $rateKey, RateLimitEntity $entity): void
    {
        if ($entity->getBlockedUntil() !== null) {
            // An expired block no longer applies; do not leave the row in a
            // state that makes the key look blocked to other workers.
            $this->updateBlockedUntil($rateKey, null);
        }
    }

    private function recordFailureWithinTransaction(
        string $rateKey,
        int $maxFailures,
        int $windowSeconds,
        int $baseCooldownSeconds,
        int $maxCooldownSeconds,
    ): void {
        $now = new DateTime();
        $windowCutoff = (clone $now)->modify("-{$windowSeconds} seconds");
        $this->incrementFailureCounter($rateKey, $now, $windowCutoff);

        $entity = $this->findOneByKey($rateKey);
        if ($entity === null || $entity->getCounter() < $maxFailures) {
            return;
        }

        $escalation = min($entity->getCounter() - $maxFailures, 30);
        $cooldown = min($baseCooldownSeconds * (2 ** $escalation), $maxCooldownSeconds);
        $blockedUntil = (clone $now)->modify("+{$cooldown} seconds");
        $this->updateBlockedUntil($rateKey, $blockedUntil);
        $this->deleteStaleEntries($rateKey, $now, $windowSeconds);
    }

    private function recordEndpointRateLimited(
        ?int $actorId,
        ?string $endpoint,
        ?string $clientAddress,
        int $retryAfter,
    ): void {
        if ($endpoint === null) {
            return;
        }
        $context = 'endpoint=' . $endpoint;
        if ($clientAddress !== null) {
            $context .= ';client=' . $clientAddress;
        }
        $context .= ';retry_after=' . $retryAfter;
        $this->auditLogService->record($actorId, AuditActionType::RATE_LIMITED, $context);
    }

    private static function loginAuditContext(string $loginName, ?string $clientAddress): string
    {
        return 'login_name=' . $loginName . ';client=' . ($clientAddress ?? 'unknown');
    }

    private static function reauthAuditContext(int $userId, ?string $clientAddress): string
    {
        return 'endpoint=reauth;user_id=' . $userId . ';client=' . ($clientAddress ?? 'unknown');
    }

    private function findOneByKey(string $rateKey): ?RateLimitEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(RateLimitEntity::class)
            ->andWhereColumn('rate_key', QueryCriteria::OPERATOR_EQUALS, 'rate_key')
            ->withParameters(['rate_key' => $rateKey])
            ->maxResults(1);

        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    private function incrementFailureCounter(string $rateKey, DateTime $now, DateTime $windowCutoff): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO rate_limit (rate_key, window_started, counter, blocked_until)
             VALUES (:rate_key, :now, 1, NULL)
             ON CONFLICT (rate_key) DO UPDATE SET
                 counter = CASE
                     WHEN rate_limit.blocked_until IS NOT NULL AND rate_limit.blocked_until > :window_cutoff
                         THEN rate_limit.counter + 1
                     WHEN rate_limit.window_started <= :window_cutoff THEN 1
                     ELSE rate_limit.counter + 1
                 END,
                 window_started = CASE
                     WHEN rate_limit.blocked_until IS NOT NULL AND rate_limit.blocked_until > :window_cutoff
                         THEN rate_limit.window_started
                     WHEN rate_limit.window_started <= :window_cutoff THEN :now
                     ELSE rate_limit.window_started
                 END'
        );
        $statement->execute([
            'rate_key' => $rateKey,
            'now' => $now->format(DateTimeFormat::SQL),
            'window_cutoff' => $windowCutoff->format(DateTimeFormat::SQL),
        ]);
    }

    private function incrementRequestCounter(string $rateKey, DateTime $now, DateTime $windowCutoff): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO rate_limit (rate_key, window_started, counter, blocked_until)
             VALUES (:rate_key, :now, 1, NULL)
             ON CONFLICT (rate_key) DO UPDATE SET
                 counter = CASE
                     WHEN rate_limit.blocked_until IS NOT NULL AND rate_limit.blocked_until > :now
                         THEN rate_limit.counter
                     WHEN rate_limit.window_started <= :window_cutoff THEN 1
                     ELSE rate_limit.counter + 1
                 END,
                 window_started = CASE
                     WHEN rate_limit.blocked_until IS NOT NULL AND rate_limit.blocked_until > :now
                         THEN rate_limit.window_started
                     WHEN rate_limit.window_started <= :window_cutoff THEN :now
                     ELSE rate_limit.window_started
                 END'
        );
        $statement->execute([
            'rate_key' => $rateKey,
            'now' => $now->format(DateTimeFormat::SQL),
            'window_cutoff' => $windowCutoff->format(DateTimeFormat::SQL),
        ]);
    }

    private function updateBlockedUntil(string $rateKey, ?DateTime $blockedUntil): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE rate_limit SET blocked_until = :blocked_until WHERE rate_key = :rate_key'
        );
        $statement->execute([
            'rate_key' => $rateKey,
            'blocked_until' => $blockedUntil?->format(DateTimeFormat::SQL),
        ]);
    }

    /**
     * Removes keys that have been inactive for several windows. Active or
     * recently blocked keys are retained so cooldown escalation still works.
     */
    private function deleteStaleEntries(string $currentKey, DateTime $now, int $windowSeconds): void
    {
        $staleCutoff = (clone $now)->modify('-' . max($windowSeconds * 10, 3600) . ' seconds');
        $statement = $this->pdo->prepare(
            'DELETE FROM rate_limit
             WHERE rate_key <> :current_key
               AND window_started < :stale_cutoff
               AND (blocked_until IS NULL OR blocked_until < :now)'
        );
        $statement->execute([
            'current_key' => $currentKey,
            'stale_cutoff' => $staleCutoff->format(DateTimeFormat::SQL),
            'now' => $now->format(DateTimeFormat::SQL),
        ]);
    }

    /**
     * @param array<string, int> $settings
     */
    private static function assertPositiveSettings(array $settings): void
    {
        foreach ($settings as $name => $value) {
            if ($value < 1) {
                throw new InvalidArgumentException("$name must be a positive integer.");
            }
        }
    }
}

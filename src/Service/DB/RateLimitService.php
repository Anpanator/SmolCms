<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTime;
use InvalidArgumentException;
use SmolCms\Data\Persistence\RateLimitEntity;

/**
 * Database-backed rate limiting shared by every PHP worker and container.
 *
 * Counters live in the rate_limit table so a limit survives process restarts
 * and is not multiplied by the number of php-fpm workers. All operations run in
 * a transaction and the counter update is a single SQLite upsert, so concurrent
 * requests cannot lose an increment.
 */
readonly class RateLimitService extends EntityService
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s';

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
        self::assertPositive('maxFailures', $maxFailures);
        self::assertPositive('windowSeconds', $windowSeconds);
        self::assertPositive('baseCooldownSeconds', $baseCooldownSeconds);
        self::assertPositive('maxCooldownSeconds', $maxCooldownSeconds);

        $this->withinTransaction(function () use (
            $rateKey,
            $maxFailures,
            $windowSeconds,
            $baseCooldownSeconds,
            $maxCooldownSeconds,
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
        });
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
    ): ?int
    {
        self::assertPositive('maxAttempts', $maxAttempts);
        self::assertPositive('windowSeconds', $windowSeconds);
        self::assertPositive('cooldownSeconds', $cooldownSeconds);

        return $this->withinTransaction(function () use (
            $rateKey,
            $maxAttempts,
            $windowSeconds,
            $cooldownSeconds,
        ): ?int {
            $now = new DateTime();
            $windowCutoff = (clone $now)->modify("-{$windowSeconds} seconds");
            $this->incrementRequestCounter($rateKey, $now, $windowCutoff);

            $entity = $this->findOneByKey($rateKey);
            if ($entity === null) {
                return null;
            }

            $blockedUntil = $entity->getBlockedUntil();
            if ($blockedUntil !== null && $blockedUntil > $now) {
                return max(1, $blockedUntil->getTimestamp() - time());
            }

            if ($entity->getCounter() > $maxAttempts) {
                $blockedUntil = (clone $now)->modify("+{$cooldownSeconds} seconds");
                $this->updateBlockedUntil($rateKey, $blockedUntil);
                $this->deleteStaleEntries($rateKey, $now, $windowSeconds);
                return $cooldownSeconds;
            }

            if ($blockedUntil !== null) {
                // An expired block no longer applies; do not leave the row in a
                // state that makes the key look blocked to other workers.
                $this->updateBlockedUntil($rateKey, null);
            }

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
            'now' => $now->format(self::DATE_FORMAT),
            'window_cutoff' => $windowCutoff->format(self::DATE_FORMAT),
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
            'now' => $now->format(self::DATE_FORMAT),
            'window_cutoff' => $windowCutoff->format(self::DATE_FORMAT),
        ]);
    }

    private function updateBlockedUntil(string $rateKey, ?DateTime $blockedUntil): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE rate_limit SET blocked_until = :blocked_until WHERE rate_key = :rate_key'
        );
        $statement->execute([
            'rate_key' => $rateKey,
            'blocked_until' => $blockedUntil?->format(self::DATE_FORMAT),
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
            'stale_cutoff' => $staleCutoff->format(self::DATE_FORMAT),
            'now' => $now->format(self::DATE_FORMAT),
        ]);
    }

    private static function assertPositive(string $name, int $value): void
    {
        if ($value < 1) {
            throw new InvalidArgumentException("$name must be a positive integer.");
        }
    }
}

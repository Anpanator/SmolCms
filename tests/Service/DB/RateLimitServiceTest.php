<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use PDO;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class RateLimitServiceTest extends FunctionalTestCase
{
    #[Autowire]
    private RateLimitService $rateLimitService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    public function testConsumeAllowsTheLimitThenBlocksAndReturnsRetryAfter(): void
    {
        $key = 'test:consume:' . bin2hex(random_bytes(4));

        self::assertNull($this->rateLimitService->consume($key, 2, 60, 60));
        self::assertNull($this->rateLimitService->consume($key, 2, 60, 60));

        $retryAfter = $this->rateLimitService->consume($key, 2, 60, 60);
        self::assertIsInt($retryAfter);
        self::assertGreaterThan(0, $retryAfter);
        self::assertLessThanOrEqual(60, $retryAfter);
        $checkedRetryAfter = $this->rateLimitService->getRetryAfterSeconds($key);
        self::assertIsInt($checkedRetryAfter);
        self::assertGreaterThan(0, $checkedRetryAfter);
        self::assertLessThanOrEqual(60, $checkedRetryAfter);

        // Blocked requests must not keep incrementing the counter.
        $counterBefore = $this->fetchCounter($key);
        self::assertIsInt($this->rateLimitService->consume($key, 2, 60, 60));
        self::assertSame($counterBefore, $this->fetchCounter($key));
    }

    public function testKeysHaveIndependentCounters(): void
    {
        $firstKey = 'test:independent:first:' . bin2hex(random_bytes(4));
        $secondKey = 'test:independent:second:' . bin2hex(random_bytes(4));

        self::assertNull($this->rateLimitService->consume($firstKey, 1, 60, 60));
        self::assertIsInt($this->rateLimitService->consume($firstKey, 1, 60, 60));
        self::assertNull($this->rateLimitService->consume($secondKey, 1, 60, 60));
    }

    public function testWindowResetStartsANewCounter(): void
    {
        $key = 'test:window:' . bin2hex(random_bytes(4));
        self::assertNull($this->rateLimitService->consume($key, 2, 60, 60));
        self::assertNull($this->rateLimitService->consume($key, 2, 60, 60));

        $this->pdo->prepare(
            'UPDATE rate_limit SET window_started = :window_started, blocked_until = NULL WHERE rate_key = :rate_key'
        )->execute([
            'window_started' => date('Y-m-d H:i:s', time() - 120),
            'rate_key' => $key,
        ]);

        self::assertNull($this->rateLimitService->consume($key, 2, 60, 60));
        self::assertSame(1, $this->fetchCounter($key), 'a new window must reset the counter');
    }

    public function testFailedLoginCooldownDoublesWithEachFailureUpToTheCap(): void
    {
        $key = 'test:login:' . bin2hex(random_bytes(4));
        $maxFailures = 5;
        $windowSeconds = 60;
        $baseCooldown = 60;
        $maxCooldown = 3600;

        for ($attempt = 0; $attempt < $maxFailures; $attempt++) {
            $this->rateLimitService->recordFailure(
                $key,
                $maxFailures,
                $windowSeconds,
                $baseCooldown,
                $maxCooldown,
            );
        }
        self::assertBetween(55, 60, $this->rateLimitService->getRetryAfterSeconds($key));

        $this->rateLimitService->recordFailure($key, $maxFailures, $windowSeconds, $baseCooldown, $maxCooldown);
        self::assertBetween(115, 120, $this->rateLimitService->getRetryAfterSeconds($key));

        $this->rateLimitService->recordFailure($key, $maxFailures, $windowSeconds, $baseCooldown, $maxCooldown);
        self::assertBetween(235, 240, $this->rateLimitService->getRetryAfterSeconds($key));

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $this->rateLimitService->recordFailure(
                $key,
                $maxFailures,
                $windowSeconds,
                $baseCooldown,
                $maxCooldown,
            );
        }
        self::assertBetween(3590, 3600, $this->rateLimitService->getRetryAfterSeconds($key));
    }

    public function testRecordFailureKeepsEscalatingAfterAnExpiredBlock(): void
    {
        $key = 'test:expired-block:' . bin2hex(random_bytes(4));
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->rateLimitService->recordFailure($key, 5, 60, 60, 3600);
        }

        $this->pdo->prepare(
            'UPDATE rate_limit SET blocked_until = :blocked_until WHERE rate_key = :rate_key'
        )->execute([
            'blocked_until' => date('Y-m-d H:i:s', time() - 1),
            'rate_key' => $key,
        ]);
        self::assertNull($this->rateLimitService->getRetryAfterSeconds($key));

        $this->rateLimitService->recordFailure($key, 5, 60, 60, 3600);
        self::assertBetween(115, 120, $this->rateLimitService->getRetryAfterSeconds($key));
    }

    public function testResetClearsTheCounterAndTheBlock(): void
    {
        $key = 'test:reset:' . bin2hex(random_bytes(4));
        $this->rateLimitService->recordFailure($key, 1, 60, 60, 3600);
        self::assertIsInt($this->rateLimitService->getRetryAfterSeconds($key));

        $this->rateLimitService->reset($key);

        self::assertNull($this->rateLimitService->getRetryAfterSeconds($key));
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM rate_limit WHERE rate_key = :rate_key');
        $statement->execute(['rate_key' => $key]);
        self::assertSame(0, (int)$statement->fetchColumn());
    }

    public function testGetRetryAfterSecondsIsNullForAnUnknownKey(): void
    {
        self::assertNull($this->rateLimitService->getRetryAfterSeconds('test:missing:' . bin2hex(random_bytes(4))));
    }

    public function testConsumeWithEndpointRecordsRateLimitedAuditInTheSameTransaction(): void
    {
        $key = 'test:audit-consume:' . bin2hex(random_bytes(4));

        self::assertNull($this->rateLimitService->consume($key, 2, 60, 60, null, 'upload'));
        self::assertNull($this->rateLimitService->consume($key, 2, 60, 60, null, 'upload'));
        $retryAfter = $this->rateLimitService->consume($key, 2, 60, 60, null, 'upload');
        self::assertIsInt($retryAfter);

        $entries = $this->rateLimitedEntries();
        self::assertCount(1, $entries);
        self::assertSame('endpoint=upload;retry_after=' . $retryAfter, $entries[0]['context']);
    }

    public function testRecordLoginFailuresRecordsLoginFailedAuditForDirectServiceCall(): void
    {
        $key = 'test:audit-login-failure:' . bin2hex(random_bytes(4));
        $loginName = 'audit-login-' . bin2hex(random_bytes(4));
        $clientAddress = '198.51.100.77';

        $this->rateLimitService->recordLoginFailures(
            [$key],
            2,
            60,
            60,
            3600,
            null,
            $loginName,
            $clientAddress,
        );

        $entries = $this->auditEntriesFor(AuditActionType::LOGIN_FAILED);
        self::assertCount(1, $entries);
        self::assertSame(
            "login_name=$loginName;client=$clientAddress",
            $entries[0]['context'],
        );
        self::assertSame(1, $this->fetchCounter($key));
    }

    public function testRecordLoginRateLimitIfBlockedRecordsRateLimitedAudit(): void
    {
        $key = 'test:audit-login-blocked:' . bin2hex(random_bytes(4));
        $loginName = 'blocked-login-' . bin2hex(random_bytes(4));
        $clientAddress = '198.51.100.88';
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->rateLimitService->recordFailure($key, 2, 60, 60, 3600);
        }

        $retryAfter = $this->rateLimitService->recordLoginRateLimitIfBlocked([$key], $loginName, $clientAddress);

        self::assertIsInt($retryAfter);
        $entries = $this->rateLimitedEntries();
        self::assertCount(1, $entries);
        self::assertSame(
            "login_name=$loginName;client=$clientAddress;limit=login;retry_after=$retryAfter",
            $entries[0]['context'],
        );
    }

    public function testRecordLoginFailuresRollsBackCountersAndAuditWhenAuditWriteFails(): void
    {
        $key = 'test:audit-login-rollback:' . bin2hex(random_bytes(4));
        $this->pdo->exec(
            "CREATE TRIGGER fail_audit_insert BEFORE INSERT ON audit_log
             BEGIN SELECT RAISE(ABORT, 'audit write failure'); END"
        );

        try {
            $this->rateLimitService->recordLoginFailures(
                [$key],
                2,
                60,
                60,
                3600,
                null,
                'rollback-login',
                '203.0.113.99',
            );
            self::fail('Recording a login failure must fail when its audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the counter transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM rate_limit WHERE rate_key = :rate_key');
        $statement->execute(['rate_key' => $key]);
        self::assertSame(0, (int)$statement->fetchColumn());
        self::assertSame([], $this->auditEntriesFor(AuditActionType::LOGIN_FAILED));
    }

    /** @return list<array{id: int, actionType: int, context: string, time: string}> */
    private function rateLimitedEntries(): array
    {
        return $this->auditEntriesFor(AuditActionType::RATE_LIMITED);
    }

    /** @return list<array{id: int, actionType: int, context: string, time: string}> */
    private function auditEntriesFor(AuditActionType $actionType): array
    {
        return array_values(array_filter(
            $this->auditLogQueryService->getRecentEntriesForUser(null, 50),
            static fn(array $entry): bool => $entry['actionType'] === $actionType->value,
        ));
    }

    private function fetchCounter(string $key): int
    {
        $statement = $this->pdo->prepare('SELECT counter FROM rate_limit WHERE rate_key = :rate_key');
        $statement->execute(['rate_key' => $key]);
        return (int)$statement->fetchColumn();
    }

    private static function assertBetween(int $minimum, int $maximum, ?int $actual): void
    {
        self::assertNotNull($actual);
        self::assertGreaterThanOrEqual($minimum, $actual);
        self::assertLessThanOrEqual($maximum, $actual);
    }
}

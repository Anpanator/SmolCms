<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use PDO;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class RateLimitServiceTest extends FunctionalTestCase
{
    #[Autowire]
    private RateLimitService $rateLimitService;

    #[Autowire]
    private PDO $pdo;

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

<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PDO;
use PDOException;
use PHPUnit\Framework\MockObject\Stub;
use SmolCms\Service\Core\HealthService;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class HealthServiceTest extends SimpleTestCase
{
    #[StubAttribute(PDO::class)]
    private PDO|Stub $pdo;

    public function testReturnsTrueWhenSelectOneSucceeds(): void
    {
        $service = new HealthService(new PDO('sqlite::memory:'));

        self::assertTrue($service->isDatabaseReachable());
    }

    public function testReturnsFalseWhenTheQueryFails(): void
    {
        $this->pdo->method('query')->willThrowException(new PDOException('database unavailable'));
        $service = new HealthService($this->pdo);

        self::assertFalse($service->isDatabaseReachable());
    }
}

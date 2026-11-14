<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PDO;
use PDOException;
use PDOStatement;
use SmolCms\Service\Core\HealthService;
use SmolCms\TestUtils\SimpleTestCase;

class HealthServiceTest extends SimpleTestCase
{
    public function testReturnsTrueWhenSelectOneSucceeds(): void
    {
        $service = new HealthService(new PDO('sqlite::memory:'));

        self::assertTrue($service->isDatabaseReachable());
    }

    public function testReturnsFalseWhenTheQueryFails(): void
    {
        $pdo = new class extends PDO {
            public function __construct()
            {
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                throw new PDOException('database unavailable');
            }
        };
        $service = new HealthService($pdo);

        self::assertFalse($service->isDatabaseReachable());
    }
}

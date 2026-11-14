<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use PDO;
use Throwable;

/**
 * Minimal readiness probe. The single SELECT 1 is deliberately outside the
 * entity services because it checks the connection itself rather than data.
 */
class HealthService
{
    public function __construct(private PDO $pdo)
    {
    }

    public function isDatabaseReachable(): bool
    {
        try {
            $statement = $this->pdo->query('SELECT 1');
            return $statement !== false && (int)$statement->fetchColumn() === 1;
        } catch (Throwable) {
            return false;
        }
    }
}

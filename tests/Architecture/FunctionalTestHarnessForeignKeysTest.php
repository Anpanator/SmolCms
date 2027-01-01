<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use PDOException;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

/**
 * Guards production parity for foreign-key enforcement in the functional harness.
 */
class FunctionalTestHarnessForeignKeysTest extends FunctionalTestCase
{
    #[Autowire]
    private PDO $pdo;

    public function testDefaultConnectionMatchesProductionAndEnforcesForeignKeys(): void
    {
        self::assertInstanceOf(DatabaseConnection::class, $this->pdo);
        self::assertSame(1, (int)$this->pdo->query('PRAGMA foreign_keys')->fetchColumn());

        try {
            $this->pdo->exec(
                'INSERT INTO share_link '
                . '(public_id, owner_id, page_key, parameters, secret, created_at) VALUES '
                . "('" . str_repeat('a', 32) . "', 999999, 'expense_calculator', "
                . "'{\"calculation\":\"5\"}', '" . str_repeat('b', 64) . "', '2026-12-28 12:00:00')"
            );
            self::fail('The functional harness must enforce foreign keys.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
        }
    }

    public function testSchemaResetRestoresForeignKeysAfterTheyAreDisabled(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        self::assertSame(0, (int)$this->pdo->query('PRAGMA foreign_keys')->fetchColumn());

        self::resetDatabaseSchema();

        self::assertSame(1, (int)$this->pdo->query('PRAGMA foreign_keys')->fetchColumn());
    }
}

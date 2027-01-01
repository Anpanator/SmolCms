<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use SmolCms\TestUtils\SimpleTestCase;

class WebAuthnReplaySchemaTest extends SimpleTestCase
{
    private const string MIGRATION = '2027-01-01_00-00-00__add_webauthn_replay_claims.sql';

    public function testConsolidatedAndMigratedReplayClaimSchemasMatch(): void
    {
        $pdo = $this->createDatabase();
        $expected = [
            'webauthn_challenge_claim' => [
                'id',
                'session_row_id',
                'challenge_hash',
                'ceremony',
                'expires_at',
                'claimed_at',
            ],
            'webauthn_assertion_claim' => [
                'id',
                'credential_id',
                'assertion_hash',
                'claimed_at',
            ],
        ];
        foreach ($expected as $table => $columns) {
            self::assertSame($columns, $this->columnNames($pdo, $table));
        }

        $pdo->exec('DROP TABLE webauthn_assertion_claim');
        $pdo->exec('DROP TABLE webauthn_challenge_claim');
        $migration = file_get_contents(ROOT_DIR . '/private/sql/' . self::MIGRATION);
        self::assertIsString($migration);
        $pdo->exec($migration);
        $pdo->exec($migration);
        foreach ($expected as $table => $columns) {
            self::assertSame($columns, $this->columnNames($pdo, $table));
        }

        $challengeForeignKey = $pdo->query(
            'PRAGMA foreign_key_list("webauthn_challenge_claim")',
        )->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($challengeForeignKey);
        self::assertSame('session', $challengeForeignKey['table']);
        self::assertSame('CASCADE', $challengeForeignKey['on_delete']);
        $assertionForeignKey = $pdo->query(
            'PRAGMA foreign_key_list("webauthn_assertion_claim")',
        )->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($assertionForeignKey);
        self::assertSame('user_webauthn_credential', $assertionForeignKey['table']);
        self::assertSame('CASCADE', $assertionForeignKey['on_delete']);
    }

    public function testMysqlReferenceContainsBothReplayClaimTables(): void
    {
        $mysql = file_get_contents(ROOT_DIR . '/private/init/init.sql');
        self::assertIsString($mysql);
        self::assertStringContainsString('CREATE TABLE webauthn_challenge_claim', $mysql);
        self::assertStringContainsString('CREATE TABLE webauthn_assertion_claim', $mysql);
        self::assertStringContainsString(
            'UNIQUE KEY uniq_webauthn_challenge_claim_session (session_row_id, challenge_hash)',
            $mysql,
        );
        self::assertStringContainsString(
            'UNIQUE KEY uniq_webauthn_assertion_claim_credential (credential_id, assertion_hash)',
            $mysql,
        );
    }

    private function createDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sql = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        self::assertIsString($sql);
        $pdo->exec($sql);
        return $pdo;
    }

    /** @return list<string> */
    private function columnNames(PDO $pdo, string $table): array
    {
        return $pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC)
            |> array_column(?, 'name');
    }
}

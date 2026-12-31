<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use PDOException;
use SmolCms\Data\Persistence\WebAuthnCredentialEntity;
use SmolCms\TestUtils\SimpleTestCase;

class WebAuthnCredentialSchemaTest extends SimpleTestCase
{
    private const string MIGRATION = '2026-12-30_00-14-22__add_user_webauthn_credential_table.sql';

    public function testConsolidatedInitDefinesWebAuthnCredentialColumnsConstraintsAndIndexes(): void
    {
        $pdo = $this->createDatabase();

        self::assertSame(
            [
                'id',
                'user_id',
                'credential_id',
                'credential_id_hash',
                'public_key',
                'algorithm',
                'sign_count',
                'name',
                'transports',
                'created_at',
                'last_used_at',
            ],
            $this->columnNames($pdo, 'user_webauthn_credential'),
        );

        $expectedTypes = [
            'user_id' => ['INTEGER', 1],
            'credential_id' => ['TEXT', 1],
            'credential_id_hash' => ['CHAR(64)', 1],
            'public_key' => ['TEXT', 1],
            'algorithm' => ['INTEGER', 1],
            'sign_count' => ['INTEGER', 1],
            'name' => ['VARCHAR(100)', 1],
            'transports' => ['VARCHAR(255)', 0],
            'created_at' => ['DATETIME', 1],
            'last_used_at' => ['DATETIME', 0],
        ];
        foreach ($expectedTypes as $column => [$type, $notNull]) {
            $info = $this->columnInfo($pdo, 'user_webauthn_credential', $column);
            self::assertSame($type, $info['type'], "Unexpected type for user_webauthn_credential.$column");
            self::assertSame(
                $notNull,
                (int)$info['notnull'],
                "Unexpected nullability for user_webauthn_credential.$column",
            );
        }
        self::assertSame(
            '0',
            (string)$this->columnInfo($pdo, 'user_webauthn_credential', 'sign_count')['dflt_value'],
        );

        self::assertSame(
            ['idx_user_webauthn_credential_user'],
            $pdo->query(
                "SELECT name FROM sqlite_master WHERE type = 'index' "
                . "AND name = 'idx_user_webauthn_credential_user' ORDER BY name"
            )->fetchAll(PDO::FETCH_COLUMN),
        );
        self::assertSame(
            ['user_id'],
            $pdo->query('PRAGMA index_info("idx_user_webauthn_credential_user")')->fetchAll(PDO::FETCH_ASSOC)
                |> array_column(?, 'name'),
        );

        $userForeignKey = $this->findForeignKey($pdo, 'user_webauthn_credential', 'user_id');
        self::assertNotNull($userForeignKey);
        self::assertSame('user', $userForeignKey['table']);
        self::assertSame('id', $userForeignKey['to']);
        self::assertSame('CASCADE', $userForeignKey['on_delete']);

        self::assertSame(-7, WebAuthnCredentialEntity::ALGORITHM_ES256);
        self::assertSame(-257, WebAuthnCredentialEntity::ALGORITHM_RS256);
    }

    public function testMysqlReferenceMatchesWebAuthnCredentialSchema(): void
    {
        $mysql = file_get_contents(ROOT_DIR . '/private/init/init.sql');
        self::assertIsString($mysql);

        self::assertStringContainsString('CREATE TABLE user_webauthn_credential', $mysql);
        self::assertStringContainsString('credential_id      TEXT NOT NULL', $mysql);
        self::assertStringContainsString('credential_id_hash CHAR(64) NOT NULL UNIQUE KEY', $mysql);
        self::assertStringContainsString('public_key         TEXT NOT NULL', $mysql);
        self::assertStringContainsString('algorithm          INT NOT NULL CHECK (algorithm IN (-7, -257))', $mysql);
        self::assertStringContainsString('sign_count         INT NOT NULL DEFAULT 0 CHECK (sign_count >= 0)', $mysql);
        self::assertStringContainsString('name               VARCHAR(100) NOT NULL', $mysql);
        self::assertStringContainsString('transports         VARCHAR(255) NULL', $mysql);
        self::assertStringContainsString('created_at         DATETIME NOT NULL', $mysql);
        self::assertStringContainsString('last_used_at       DATETIME NULL', $mysql);
        self::assertStringContainsString(
            'CONSTRAINT fk_user_webauthn_credential_user '
            . 'FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE',
            $mysql,
        );
        self::assertStringContainsString('KEY idx_user_webauthn_credential_user (user_id)', $mysql);
    }

    public function testDefaultsAcceptValidAlgorithmsAndRejectInvalidRows(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);

        $pdo->exec(
            "INSERT INTO user_webauthn_credential "
            . "(user_id, credential_id, credential_id_hash, public_key, algorithm, name, created_at) "
            . "VALUES (1, 'credential-default', '" . hash('sha256', 'credential-default') . "', "
            . "'cHVibGljLWtleQ', -7, 'Security key', '2026-12-30 10:00:00')"
        );
        $row = $pdo->query(
            'SELECT sign_count, transports, last_used_at FROM user_webauthn_credential'
        )->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['sign_count' => 0, 'transports' => null, 'last_used_at' => null], $row);

        $this->insertCredential($pdo, 1, 'credential-rs256', ['algorithm' => -257]);
        self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM user_webauthn_credential')->fetchColumn());

        $invalidRows = [
            'unsupported algorithm' => ['algorithm' => -8],
            'zero algorithm' => ['algorithm' => 0],
            'negative sign count' => ['sign_count' => -1],
            'missing user' => ['user_id' => 999],
            'duplicate credential hash' => [
                'credential_id_hash' => hash('sha256', 'credential-default'),
            ],
        ];
        foreach ($invalidRows as $label => $overrides) {
            try {
                $this->insertCredential($pdo, 1, 'invalid-' . $label, $overrides);
                self::fail("Expected the schema to reject $label.");
            } catch (PDOException $exception) {
                self::assertMatchesRegularExpression(
                    '/CHECK constraint failed|FOREIGN KEY constraint failed|UNIQUE constraint failed/',
                    $exception->getMessage(),
                    "Unexpected failure for $label",
                );
            }
        }
        self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM user_webauthn_credential')->fetchColumn());
    }

    public function testDeletingUserCascadesToCredentials(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);
        $this->insertUser($pdo, 2);
        $this->insertCredential($pdo, userId: 1, credentialId: 'cascade-one');
        $this->insertCredential($pdo, userId: 2, credentialId: 'cascade-two');

        $pdo->exec('DELETE FROM user WHERE id = 1');

        self::assertSame(
            ['cascade-two'],
            $pdo->query('SELECT credential_id FROM user_webauthn_credential')->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    public function testForwardMigrationCreatesWebAuthnCredentialTableAndIndexIdempotently(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec('DROP TABLE user_webauthn_credential');

        $migration = file_get_contents(ROOT_DIR . '/private/sql/' . self::MIGRATION);
        self::assertIsString($migration);
        $pdo->exec($migration);
        $pdo->exec($migration);

        self::assertSame(
            [
                'id',
                'user_id',
                'credential_id',
                'credential_id_hash',
                'public_key',
                'algorithm',
                'sign_count',
                'name',
                'transports',
                'created_at',
                'last_used_at',
            ],
            $this->columnNames($pdo, 'user_webauthn_credential'),
        );
        self::assertSame(
            ['idx_user_webauthn_credential_user'],
            $pdo->query(
                "SELECT name FROM sqlite_master WHERE type = 'index' "
                . "AND name = 'idx_user_webauthn_credential_user' ORDER BY name"
            )->fetchAll(PDO::FETCH_COLUMN),
        );

        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);
        $this->insertCredential($pdo, userId: 1, credentialId: 'migrated-credential');
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM user_webauthn_credential')->fetchColumn());

        try {
            $this->insertCredential($pdo, 1, 'migrated-invalid', ['algorithm' => -8]);
            self::fail('The migrated schema must enforce the algorithm CHECK constraint.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('CHECK constraint failed', $exception->getMessage());
        }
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

    /**
     * @return list<string>
     */
    private function columnNames(PDO $pdo, string $table): array
    {
        return $pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC)
            |> array_column(?, 'name');
    }

    /**
     * @return array<string, mixed>
     */
    private function columnInfo(PDO $pdo, string $table, string $column): array
    {
        foreach ($pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC) as $info) {
            if (($info['name'] ?? null) === $column) {
                return $info;
            }
        }
        self::fail("Missing column $table.$column");
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findForeignKey(PDO $pdo, string $table, string $column): ?array
    {
        foreach ($pdo->query('PRAGMA foreign_key_list("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC) as $foreignKey) {
            if (($foreignKey['from'] ?? null) === $column) {
                return $foreignKey;
            }
        }
        return null;
    }

    private function insertUser(PDO $pdo, int $id): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO user (id, login_name, password, display_name, state, register_date, access_level) '
            . 'VALUES (:id, :login_name, :password, :display_name, :state, :register_date, :access_level)'
        );
        self::assertNotFalse($statement);
        $statement->execute([
            'id' => $id,
            'login_name' => 'webauthn-schema-user-' . $id,
            'password' => 'hash',
            'display_name' => 'WebAuthn Schema User ' . $id,
            'state' => 'active',
            'register_date' => '2026-12-30 00:00:00',
            'access_level' => 10,
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function insertCredential(
        PDO $pdo,
        int $userId,
        string $credentialId,
        array $overrides = [],
    ): void {
        $row = array_merge([
            'user_id' => $userId,
            'credential_id' => $credentialId,
            'credential_id_hash' => hash('sha256', $credentialId),
            'public_key' => 'cHVibGljLWtleQ',
            'algorithm' => -7,
            'sign_count' => 0,
            'name' => 'Security key',
            'transports' => null,
            'created_at' => '2026-12-30 10:00:00',
            'last_used_at' => null,
        ], $overrides);
        $statement = $pdo->prepare(
            'INSERT INTO user_webauthn_credential '
            . '(user_id, credential_id, credential_id_hash, public_key, algorithm, sign_count, name, '
            . 'transports, created_at, last_used_at) VALUES '
            . '(:user_id, :credential_id, :credential_id_hash, :public_key, :algorithm, :sign_count, :name, '
            . ':transports, :created_at, :last_used_at)'
        );
        self::assertNotFalse($statement);
        foreach ($row as $name => $value) {
            $statement->bindValue(
                ':' . $name,
                $value,
                match (true) {
                    $value === null => PDO::PARAM_NULL,
                    is_int($value) => PDO::PARAM_INT,
                    default => PDO::PARAM_STR,
                },
            );
        }
        $statement->execute();
    }
}

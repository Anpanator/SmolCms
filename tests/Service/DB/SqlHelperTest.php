<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use PDO;
use PDOException;
use Pdo\Sqlite;
use RuntimeException;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\DB\SqlHelper;
use SmolCms\TestUtils\SimpleTestCase;

class SqlHelperTest extends SimpleTestCase
{
    public function testEscapeLikePatternEscapesEveryWildcardAndTheEscapeCharacter(): void
    {
        self::assertSame('plain text', SqlHelper::escapeLikePattern('plain text'));
        self::assertSame('100\\%', SqlHelper::escapeLikePattern('100%'));
        self::assertSame('a\\_b', SqlHelper::escapeLikePattern('a_b'));
        self::assertSame('a\\\\b', SqlHelper::escapeLikePattern('a\\b'));
        self::assertSame('\\\\\\%\\_', SqlHelper::escapeLikePattern('\\%_'));
    }

    public function testFoldCaseUsesUnicodeFoldingAndEscapesLiteralLikePatterns(): void
    {
        self::assertSame('ärger éclair strasse', SqlHelper::foldCase('Ärger Éclair Straße'));
        self::assertSame('%100\\%\\_ä%', SqlHelper::foldCaseLikePattern('100%_Ä'));
        self::assertSame('smolcms_unicode_fold(title)', SqlHelper::foldCaseSql('title'));
    }

    public function testRegisterSqliteFunctionsRegistersUnicodeCaseFold(): void
    {
        $pdo = $this->createSqliteConnection();
        SqlHelper::registerSqliteFunctions($pdo);

        self::assertSame(
            'ärger éclair strasse',
            $pdo->query("SELECT smolcms_unicode_fold('Ärger Éclair Straße')")->fetchColumn(),
        );
        self::assertNull(
            $pdo->query('SELECT smolcms_unicode_fold(NULL)')->fetchColumn(),
        );
    }

    public function testQuoteIdentifierDoublesEmbeddedDoubleQuotes(): void
    {
        self::assertSame('"user"', SqlHelper::quoteIdentifier('user'));
        self::assertSame('"weird""name"', SqlHelper::quoteIdentifier('weird"name'));
        self::assertSame('""', SqlHelper::quoteIdentifier(''));
    }

    public function testIsUniqueConstraintViolationRecognizesRealSqliteUniqueAndPrimaryKeyFailures(): void
    {
        $pdo = $this->createSqliteConnection();
        $pdo->exec('CREATE TABLE unique_test (id INTEGER PRIMARY KEY, name TEXT UNIQUE)');
        $pdo->exec("INSERT INTO unique_test (id, name) VALUES (1, 'duplicate')");

        $uniqueFailure = $this->captureFailure($pdo, "INSERT INTO unique_test (name) VALUES ('duplicate')");
        self::assertSame('23000', $uniqueFailure->errorInfo[0] ?? null);
        self::assertSame(19, $uniqueFailure->errorInfo[1] ?? null);
        self::assertStringContainsString('UNIQUE constraint failed', $uniqueFailure->getMessage());
        self::assertTrue(SqlHelper::isUniqueConstraintViolation($uniqueFailure));

        $primaryKeyFailure = $this->captureFailure(
            $pdo,
            "INSERT INTO unique_test (id, name) VALUES (1, 'other')",
        );
        self::assertStringContainsString('UNIQUE constraint failed', $primaryKeyFailure->getMessage());
        self::assertTrue(SqlHelper::isUniqueConstraintViolation($primaryKeyFailure));

        self::assertTrue(SqlHelper::isUniqueConstraintViolation(
            new PersistenceException(
                'Failed to save new entity',
                new PersistenceException('Database operation failed', $uniqueFailure),
            ),
        ));

        $primaryKeyMessage = new PDOException('PRIMARY KEY constraint failed: unique_test.id');
        $primaryKeyMessage->errorInfo = ['23000', 19, 'PRIMARY KEY constraint failed: unique_test.id'];
        self::assertTrue(SqlHelper::isUniqueConstraintViolation($primaryKeyMessage));
    }

    public function testIsUniqueConstraintViolationRejectsOtherSqliteConstraintFailures(): void
    {
        $pdo = $this->createSqliteConnection();
        $pdo->exec(
            'CREATE TABLE parent ('
            . 'id INTEGER PRIMARY KEY, '
            . 'name TEXT NOT NULL, '
            . 'score INTEGER CHECK (score > 0)'
            . ')'
        );
        $pdo->exec(
            'CREATE TABLE child ('
            . 'id INTEGER PRIMARY KEY, '
            . 'parent_id INTEGER NOT NULL REFERENCES parent (id)'
            . ')'
        );
        $pdo->exec("INSERT INTO parent (id, name, score) VALUES (1, 'valid', 1)");

        $notNullFailure = $this->captureFailure(
            $pdo,
            'INSERT INTO parent (id, name, score) VALUES (2, NULL, 1)',
        );
        $checkFailure = $this->captureFailure(
            $pdo,
            "INSERT INTO parent (id, name, score) VALUES (2, 'valid', 0)",
        );
        $foreignKeyFailure = $this->captureFailure(
            $pdo,
            'INSERT INTO child (id, parent_id) VALUES (1, 999)',
        );

        $triggerName = 'arbitrary_failure_' . bin2hex(random_bytes(4));
        $pdo->exec(
            "CREATE TRIGGER $triggerName BEFORE INSERT ON parent "
            . "WHEN NEW.name = 'triggered' BEGIN SELECT RAISE(ABORT, 'custom trigger failure'); END",
        );
        $triggerFailure = $this->captureFailure(
            $pdo,
            "INSERT INTO parent (id, name, score) VALUES (3, 'triggered', 1)",
        );
        $missingTableFailure = $this->captureFailure($pdo, 'SELECT * FROM missing_table');

        foreach ([
                     'NOT NULL' => $notNullFailure,
                     'CHECK' => $checkFailure,
                     'FOREIGN KEY' => $foreignKeyFailure,
                     'trigger' => $triggerFailure,
                 ] as $label => $failure) {
            self::assertSame('23000', $failure->errorInfo[0] ?? null, $label);
            self::assertSame(19, $failure->errorInfo[1] ?? null, $label);
            self::assertFalse(SqlHelper::isUniqueConstraintViolation($failure), $label);
        }
        self::assertFalse(SqlHelper::isUniqueConstraintViolation($missingTableFailure));
        self::assertFalse(SqlHelper::isUniqueConstraintViolation(
            new PersistenceException('Failed to save new entity', $foreignKeyFailure),
        ));
    }

    public function testIsUniqueConstraintViolationUsesStructuredDriverInformation(): void
    {
        $sqliteDuplicate = new PDOException('UNIQUE constraint failed: tag.name');
        $sqliteDuplicate->errorInfo = ['23000', 19, 'UNIQUE constraint failed: tag.name'];
        self::assertTrue(SqlHelper::isUniqueConstraintViolation($sqliteDuplicate));

        $sqliteNotNull = new PDOException('NOT NULL constraint failed: tag.name');
        $sqliteNotNull->errorInfo = ['23000', 19, 'NOT NULL constraint failed: tag.name'];
        self::assertFalse(SqlHelper::isUniqueConstraintViolation($sqliteNotNull));

        $mysqlDuplicate = new PDOException('Duplicate failure');
        $mysqlDuplicate->errorInfo = ['23000', 1062, 'Duplicate entry for key user.login_name'];
        self::assertTrue(SqlHelper::isUniqueConstraintViolation($mysqlDuplicate));

        $sqlServerDuplicate = new PDOException('Unique index failure');
        $sqlServerDuplicate->errorInfo = ['23000', 2601, 'Cannot insert duplicate key row'];
        self::assertTrue(SqlHelper::isUniqueConstraintViolation($sqlServerDuplicate));

        $postgresDuplicate = new PDOException('duplicate key value violates unique constraint');
        $postgresDuplicate->errorInfo = ['23505', 7, 'duplicate key value violates unique constraint'];
        self::assertTrue(SqlHelper::isUniqueConstraintViolation($postgresDuplicate));

        $foreignKeyFailure = new PDOException('Foreign key failure');
        $foreignKeyFailure->errorInfo = ['23000', 1452, 'Cannot add or update a child row'];
        self::assertFalse(SqlHelper::isUniqueConstraintViolation($foreignKeyFailure));

        $missingTable = new PDOException('Missing table');
        $missingTable->errorInfo = ['HY000', 1, 'no such table'];
        self::assertFalse(SqlHelper::isUniqueConstraintViolation($missingTable));

        $bareSqlState = new PDOException('Generic integrity failure');
        $bareSqlState->errorInfo = ['23000', null, 'Generic integrity failure'];
        self::assertFalse(SqlHelper::isUniqueConstraintViolation($bareSqlState));
        self::assertFalse(SqlHelper::isUniqueConstraintViolation(
            new PDOException('Generic integrity failure', 23000),
        ));

        self::assertFalse(SqlHelper::isUniqueConstraintViolation(
            new RuntimeException('UNIQUE constraint failed: tag.name'),
        ));
        self::assertFalse(SqlHelper::isUniqueConstraintViolation(
            new PersistenceException('connection lost', new RuntimeException('database is locked')),
        ));
    }

    private function createSqliteConnection(): PDO
    {
        $pdo = new Sqlite('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON');
        return $pdo;
    }

    private function captureFailure(PDO $pdo, string $sql): PDOException
    {
        try {
            $pdo->exec($sql);
        } catch (PDOException $exception) {
            return $exception;
        }
        self::fail("Expected SQL to fail: $sql");
    }
}

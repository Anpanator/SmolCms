<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Session;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\Service\Core\ServiceResolver;
use SmolCms\Service\Core\Session\SessionHandler;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

/**
 * Two real SQLite connections against one file: an in-memory database cannot be
 * shared, so this is the only way to prove a write that started before a
 * concurrent destroy cannot recreate the session row.
 */
class SessionHandlerConcurrencyTest extends SimpleTestCase
{
    private static string $databaseFile;

    #[Stub(ServiceResolver::class)]
    private ServiceResolver|MockObject $serviceResolver;

    private DatabaseConnection $firstConnection;
    private DatabaseConnection $secondConnection;
    private SessionEntityService $firstEntityService;
    private SessionEntityService $secondEntityService;
    private SessionHandler $firstHandler;
    private SessionHandler $secondHandler;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            self::fail('HOME must be set for the isolated session database.');
        }
        $scratchDirectory = $home . '/tmp';
        if (!is_dir($scratchDirectory)) {
            mkdir($scratchDirectory, 0777, true);
        }
        $databaseFile = tempnam($scratchDirectory, 'smolcms-session-cas-');
        if ($databaseFile === false) {
            self::fail('Could not create a temporary database file.');
        }
        self::$databaseFile = $databaseFile;

        $connection = new DatabaseConnection('sqlite:' . $databaseFile);
        $schema = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        if ($schema === false) {
            self::fail('Could not read the SQLite schema.');
        }
        $connection->exec($schema);
        $connection = null;
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        foreach ([
            self::$databaseFile,
            self::$databaseFile . '-wal',
            self::$databaseFile . '-shm',
        ] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $caseConverter = new CaseConverter();
        $entityAttributeProcessor = new EntityAttributeProcessor($caseConverter);
        $queryBuilder = new QueryBuilder($entityAttributeProcessor);

        $this->firstConnection = new DatabaseConnection('sqlite:' . self::$databaseFile);
        $this->secondConnection = new DatabaseConnection('sqlite:' . self::$databaseFile);
        $this->firstEntityService = new SessionEntityService(
            $this->firstConnection,
            $caseConverter,
            $queryBuilder,
            $entityAttributeProcessor,
        );
        $this->secondEntityService = new SessionEntityService(
            $this->secondConnection,
            $caseConverter,
            $queryBuilder,
            $entityAttributeProcessor,
        );

        $validator = new Validator($this->serviceResolver);
        $this->firstHandler = new SessionHandler($this->firstEntityService, $validator);
        $this->secondHandler = new SessionHandler($this->secondEntityService, $validator);
    }

    protected function tearDown(): void
    {
        unset(
            $this->firstHandler,
            $this->secondHandler,
            $this->firstEntityService,
            $this->secondEntityService,
            $this->firstConnection,
            $this->secondConnection,
        );
        parent::tearDown();
    }

    public function testChangedWriteAfterDestroyDoesNotRecreateTheSession(): void
    {
        $sessionId = 'cas-destroyed-session';
        $this->seedSession($sessionId, 'original-data', new DateTime('2000-01-01 00:00:00'));
        self::assertTrue($this->firstHandler->validateId($sessionId));

        self::assertTrue($this->secondHandler->destroy($sessionId));
        self::assertNull($this->secondEntityService->findOneBySessionId($sessionId));

        self::assertTrue(
            $this->firstHandler->write($sessionId, 'stale-changed-data'),
            'A discarded stale write reports success so PHP does not warn at shutdown.',
        );
        self::assertNull($this->firstEntityService->findOneBySessionId($sessionId));
        self::assertNull($this->secondEntityService->findOneBySessionId($sessionId));
    }

    public function testUnchangedWriteAfterDestroyStaysANoOp(): void
    {
        $sessionId = 'cas-unchanged-session';
        $this->seedSession($sessionId, 'original-data', new DateTime('2000-01-01 00:00:00'));
        self::assertTrue($this->firstHandler->validateId($sessionId));

        self::assertTrue($this->secondHandler->destroy($sessionId));

        self::assertTrue($this->firstHandler->write($sessionId, 'original-data'));
        self::assertNull($this->firstEntityService->findOneBySessionId($sessionId));
        self::assertNull($this->secondEntityService->findOneBySessionId($sessionId));
    }

    public function testDestroyThenWriteOnOneHandlerDoesNotRecreateTheSession(): void
    {
        $sessionId = 'cas-destroy-then-write';
        $this->seedSession($sessionId, 'original-data', new DateTime());
        self::assertTrue($this->firstHandler->validateId($sessionId));

        self::assertTrue($this->firstHandler->destroy($sessionId));
        self::assertTrue($this->firstHandler->write($sessionId, 'stale-data'));

        self::assertNull($this->firstEntityService->findOneBySessionId($sessionId));
        self::assertNull($this->secondEntityService->findOneBySessionId($sessionId));
    }

    public function testRotationLeavesTheOldIdentifierAbsentAndWritesTheNewOne(): void
    {
        $oldSessionId = 'cas-rotated-old';
        $newSessionId = 'cas-rotated-new';
        $this->seedSession($oldSessionId, 'original-data', new DateTime());
        self::assertTrue($this->firstHandler->validateId($oldSessionId));
        self::assertTrue($this->secondHandler->validateId($oldSessionId));

        // The second request rotates the identifier, deleting the old row and
        // writing the new one before the first request flushes its stale data.
        self::assertTrue($this->secondHandler->destroy($oldSessionId));
        self::assertTrue($this->secondHandler->write($newSessionId, 'rotated-data'));

        self::assertTrue($this->firstHandler->write($oldSessionId, 'stale-data'));

        self::assertNull($this->firstEntityService->findOneBySessionId($oldSessionId));
        self::assertNull($this->secondEntityService->findOneBySessionId($oldSessionId));
        $newSession = $this->secondEntityService->findOneBySessionId($newSessionId);
        self::assertNotNull($newSession);
        self::assertSame('rotated-data', $newSession->getData());
    }

    public function testUpdateTimestampAfterDestroyIsDiscarded(): void
    {
        $sessionId = 'cas-destroyed-touch';
        $this->seedSession($sessionId, 'original-data', new DateTime('2000-01-01 00:00:00'));
        self::assertTrue($this->firstHandler->validateId($sessionId));

        self::assertTrue($this->secondHandler->destroy($sessionId));

        self::assertTrue(
            $this->firstHandler->updateTimestamp($sessionId, 'original-data'),
            'A discarded activity refresh reports success so PHP does not warn at shutdown.',
        );
        self::assertNull($this->firstEntityService->findOneBySessionId($sessionId));
        self::assertNull($this->secondEntityService->findOneBySessionId($sessionId));
    }

    public function testUpdateTimestampForAMissingRowIsADiscard(): void
    {
        $sessionId = 'cas-missing-touch';
        self::assertTrue($this->firstHandler->updateTimestamp($sessionId, 'data'));
        self::assertNull($this->firstEntityService->findOneBySessionId($sessionId));
    }

    public function testChangedWritesToALiveSessionKeepLastWriteWins(): void
    {
        $sessionId = 'cas-live-session';
        $this->seedSession($sessionId, 'original-data', new DateTime());
        self::assertTrue($this->firstHandler->validateId($sessionId));
        self::assertTrue($this->secondHandler->validateId($sessionId));

        self::assertTrue($this->firstHandler->write($sessionId, 'first-change'));
        self::assertTrue($this->secondHandler->write($sessionId, 'second-change'));

        $session = $this->firstEntityService->findOneBySessionId($sessionId);
        self::assertNotNull($session);
        self::assertSame('second-change', $session->getData());
    }

    public function testWebAuthnChallengeClaimsRejectCompetingAndStaleWrites(): void
    {
        foreach (['login', 'reauth'] as $ceremony) {
            $sessionId = 'cas-webauthn-' . $ceremony;
            $originalData = 'original-' . $ceremony;
            $claimedData = 'claimed-' . $ceremony;
            $this->seedSession($sessionId, $originalData, new DateTime());
            self::assertTrue($this->firstHandler->validateId($sessionId));
            $session = $this->firstEntityService->findOneBySessionId($sessionId);
            self::assertNotNull($session);
            $rowId = $session->getId();
            self::assertNotNull($rowId);
            $challengeHash = hash('sha256', $ceremony . '-challenge');
            $claimedAt = new DateTime();

            self::assertTrue($this->firstEntityService->claimWebAuthnChallenge(
                $sessionId,
                $rowId,
                $originalData,
                $claimedData,
                $challengeHash,
                $ceremony,
                time() + 300,
                $claimedAt,
            ));
            self::assertFalse($this->secondEntityService->claimWebAuthnChallenge(
                $sessionId,
                $rowId,
                $originalData,
                'stale-' . $ceremony,
                $challengeHash,
                $ceremony,
                time() + 300,
                $claimedAt,
            ));
            self::assertFalse($this->secondEntityService->claimWebAuthnChallenge(
                $sessionId,
                $rowId,
                $claimedData,
                'duplicate-' . $ceremony,
                $challengeHash,
                $ceremony,
                time() + 300,
                $claimedAt,
            ));

            self::assertTrue($this->firstHandler->writeWebAuthnState($sessionId, 'stale-write-' . $ceremony));
            $stored = $this->secondEntityService->findOneBySessionId($sessionId);
            self::assertNotNull($stored);
            self::assertSame($claimedData, $stored->getData());
            $statement = $this->firstConnection->prepare(
                'SELECT COUNT(*) FROM webauthn_challenge_claim WHERE session_row_id = :row_id',
            );
            $statement->execute(['row_id' => $rowId]);
            self::assertSame(1, (int)$statement->fetchColumn());
        }
    }

    public function testNewAndExistingWritesOnAFileBackedConnection(): void
    {
        $sessionId = 'cas-new-session';
        self::assertTrue($this->firstHandler->write($sessionId, 'new-data'));
        $session = $this->secondEntityService->findOneBySessionId($sessionId);
        self::assertNotNull($session);
        self::assertSame('new-data', $session->getData());

        self::assertTrue($this->firstHandler->write($sessionId, 'updated-data'));
        $session = $this->secondEntityService->findOneBySessionId($sessionId);
        self::assertNotNull($session);
        self::assertSame('updated-data', $session->getData());
    }

    private function seedSession(string $sessionId, string $data, DateTime $created): void
    {
        $this->firstEntityService->insert($sessionId, $data, $created);
    }
}

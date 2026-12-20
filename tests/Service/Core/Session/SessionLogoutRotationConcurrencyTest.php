<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Session;

use Closure;
use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\Service\Core\ServiceResolver;
use SmolCms\Service\Core\Session\SessionHandler;
use SmolCms\Service\Core\Session\SessionSecurityService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\User\UserManagementPolicy;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

/** Two real connections prove that a post-logout rotation cannot insert N. */
class SessionLogoutRotationConcurrencyTest extends SimpleTestCase
{
    private static string $databaseFile;

    #[Stub(ServiceResolver::class)]
    private ServiceResolver|MockObject $serviceResolver;

    private DatabaseConnection $firstConnection;
    private DatabaseConnection $secondConnection;
    private SessionEntityService $firstSessions;
    private SessionEntityService $secondSessions;
    private SessionSecurityService $firstSecurity;
    private SessionSecurityService $secondSecurity;
    private SessionHandler $firstHandler;
    private SessionHandler $secondHandler;
    private UserService $firstUsers;
    private UserService $secondUsers;
    private GenerationRaceHook $hook;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            self::fail('HOME must be set for the isolated logout-rotation database.');
        }
        $scratchDirectory = $home . '/tmp';
        if (!is_dir($scratchDirectory)) {
            mkdir($scratchDirectory, 0777, true);
        }
        $databaseFile = tempnam($scratchDirectory, 'smolcms-logout-rotation-');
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
        $this->firstConnection = new DatabaseConnection('sqlite:' . self::$databaseFile);
        $this->secondConnection = new DatabaseConnection('sqlite:' . self::$databaseFile);
        $caseConverter = new CaseConverter();
        $processor = new EntityAttributeProcessor($caseConverter);
        $queryBuilder = new QueryBuilder($processor);
        $this->hook = new GenerationRaceHook();
        $this->firstSessions = new GenerationRaceSessionEntityService(
            $this->firstConnection,
            $caseConverter,
            $queryBuilder,
            $processor,
            $this->hook,
        );
        $this->secondSessions = new SessionEntityService(
            $this->secondConnection,
            $caseConverter,
            $queryBuilder,
            $processor,
        );
        $this->firstUsers = $this->createUserService(
            $this->firstConnection,
            $caseConverter,
            $queryBuilder,
            $processor,
        );
        $this->secondUsers = $this->createUserService(
            $this->secondConnection,
            $caseConverter,
            $queryBuilder,
            $processor,
        );
        $validator = new Validator($this->serviceResolver);
        $this->firstSecurity = new SessionSecurityService($this->firstSessions);
        $this->secondSecurity = new SessionSecurityService($this->secondSessions);
        $this->firstHandler = new SessionHandler($this->firstSessions, $validator, $this->firstSecurity);
        $this->secondHandler = new SessionHandler($this->secondSessions, $validator, $this->secondSecurity);
    }

    protected function tearDown(): void
    {
        $this->hook->reset();
        unset(
            $this->hook,
            $this->firstHandler,
            $this->secondHandler,
            $this->firstSecurity,
            $this->secondSecurity,
            $this->firstSessions,
            $this->secondSessions,
            $this->firstUsers,
            $this->secondUsers,
            $this->firstConnection,
            $this->secondConnection,
        );
        parent::tearDown();
    }

    public function testLogoutGenerationBlocksFreshRotationAndPreservesNormalRotation(): void
    {
        $user = new UserEntity(
            id: null,
            loginName: 'logout-rotation-' . bin2hex(random_bytes(4)),
            password: 'unused',
            displayName: 'Logout Rotation User',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->firstUsers->saveAsNew($user);
        $userId = $user->getId();
        self::assertNotNull($userId);
        $oldSessionId = 'logout-rotation-old-' . bin2hex(random_bytes(8));
        $this->firstSessions->insert($oldSessionId, 'old-authenticated-data', new DateTime());
        $this->firstSecurity->bind($userId, 0);

        // Normal rotation still inserts a fresh identifier while the generation
        // is current.
        $normalRotationId = 'logout-rotation-normal-' . bin2hex(random_bytes(8));
        self::assertTrue($this->firstHandler->write($normalRotationId, 'normal-rotated-data'));
        self::assertNotNull($this->secondSessions->findOneBySessionId($normalRotationId));

        // This is the persistence part of a concurrent logout: advance the
        // user-wide generation and delete the captured old row on connection B.
        $this->secondSessions->runInTransaction(function () use ($userId, $oldSessionId): void {
            $this->secondSessions->advanceLogoutGeneration($userId);
            $this->secondSessions->deleteBySessionId($oldSessionId);
        });
        self::assertSame(1, $this->firstSessions->getLogoutGeneration($userId));

        $freshRotatedId = 'logout-rotation-fresh-' . bin2hex(random_bytes(8));
        self::assertTrue($this->firstHandler->write($freshRotatedId, 'stale-authenticated-data'));
        self::assertTrue($this->firstHandler->write($oldSessionId, 'stale-old-data'));

        self::assertNull($this->firstSessions->findOneBySessionId($freshRotatedId));
        self::assertNull($this->secondSessions->findOneBySessionId($freshRotatedId));
        self::assertFalse($this->firstHandler->validateId($freshRotatedId));
        self::assertFalse($this->secondHandler->validateId($freshRotatedId));
        self::assertNull($this->firstSessions->findOneBySessionId($oldSessionId));
        self::assertNull($this->secondSessions->findOneBySessionId($oldSessionId));

        // A row written before logout remains bound to the old generation and
        // therefore cannot be resumed as authenticated after the advance.
        $this->secondSecurity->bind($userId, 0);
        self::assertFalse($this->secondSecurity->isCurrent());
        self::assertNotNull($this->secondUsers->findOneById($userId));
    }

    public function testLogoutBetweenRotationAndConditionalInsertPreventsFreshRowAndResume(): void
    {
        $user = new UserEntity(
            id: null,
            loginName: 'logout-rotation-atomic-' . bin2hex(random_bytes(4)),
            password: 'unused',
            displayName: 'Logout Rotation Atomic User',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->firstUsers->saveAsNew($user);
        $userId = $user->getId();
        self::assertNotNull($userId);
        $oldSessionId = 'logout-rotation-atomic-old-' . bin2hex(random_bytes(8));
        $this->firstSessions->insert($oldSessionId, 'old-authenticated-data', new DateTime());
        $this->firstSecurity->bind($userId, 0);
        $freshRotatedId = 'logout-rotation-atomic-fresh-' . bin2hex(random_bytes(8));
        $hookRan = false;

        // Pause immediately before the single generation-conditioned INSERT.
        // Connection B can now commit logout before that statement executes;
        // the statement must observe generation 1 and insert no fresh row.
        $this->hook->setBeforeInsert(function () use ($userId, $oldSessionId, &$hookRan): void {
            $this->secondSessions->runInTransaction(function () use ($userId, $oldSessionId): void {
                $this->secondSessions->advanceLogoutGeneration($userId);
                $this->secondSessions->deleteBySessionId($oldSessionId);
            });
            $hookRan = true;
        });

        self::assertTrue($this->firstHandler->write($freshRotatedId, 'stale-authenticated-data'));
        self::assertTrue($hookRan, 'The synchronized logout must run before the conditional INSERT.');
        self::assertSame(1, $this->firstSessions->getLogoutGeneration($userId));
        self::assertNull($this->firstSessions->findOneBySessionId($freshRotatedId));
        self::assertNull($this->secondSessions->findOneBySessionId($freshRotatedId));
        self::assertFalse($this->firstHandler->validateId($freshRotatedId));
        self::assertFalse($this->secondHandler->validateId($freshRotatedId));
        self::assertSame('', $this->secondHandler->read($freshRotatedId));
        self::assertNull($this->firstSessions->findOneBySessionId($oldSessionId));
        self::assertNull($this->secondSessions->findOneBySessionId($oldSessionId));
    }

    private function createUserService(
        DatabaseConnection $connection,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $processor,
    ): UserService {
        $audit = new AuditLogService($connection, $caseConverter, $queryBuilder, $processor);
        return new UserService(
            $connection,
            $caseConverter,
            $queryBuilder,
            $processor,
            $audit,
            new UserManagementPolicy(),
            new SessionEntityService($connection, $caseConverter, $queryBuilder, $processor),
        );
    }
}

final class GenerationRaceHook
{
    private ?Closure $beforeInsert = null;

    public function setBeforeInsert(?Closure $callback): void
    {
        $this->beforeInsert = $callback;
    }

    public function runBeforeInsert(): void
    {
        $callback = $this->beforeInsert;
        $this->beforeInsert = null;
        if ($callback !== null) {
            $callback();
        }
    }

    public function reset(): void
    {
        $this->beforeInsert = null;
    }
}

readonly class GenerationRaceSessionEntityService extends SessionEntityService
{
    public function __construct(
        DatabaseConnection $connection,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $processor,
        private GenerationRaceHook $hook,
    ) {
        parent::__construct($connection, $caseConverter, $queryBuilder, $processor);
    }

    public function insertForGeneration(
        string $sessionId,
        string $data,
        DateTime $created,
        int $userId,
        int $expectedGeneration,
    ): bool {
        $this->hook->runBeforeInsert();
        return parent::insertForGeneration($sessionId, $data, $created, $userId, $expectedGeneration);
    }
}

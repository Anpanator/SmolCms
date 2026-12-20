<?php
declare(strict_types=1);

namespace SmolCms\Test\Controller;

use Closure;
use PDO;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Authentication\PasswordService;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\User\UserManagementPolicy;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

/**
 * Runs the real login and administrative services on two SQLite connections.
 * The hook pauses immediately before the legacy password write, when the
 * administrative connection can commit its update without a lock conflict.
 */
class AuthControllerRehashRaceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    private static string $databaseFile;
    private static RehashRaceHook $hook;

    #[Autowire]
    private SessionService $sessionService;

    private ?ServiceBuilder $secondBuilder = null;

    public static function setUpBeforeClass(): void
    {
        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            self::fail('HOME must be set for the isolated rehash-race database.');
        }
        $scratchDirectory = $home . '/tmp';
        if (!is_dir($scratchDirectory)) {
            mkdir($scratchDirectory, 0777, true);
        }
        $databaseFile = tempnam($scratchDirectory, 'smolcms-rehash-race-');
        if ($databaseFile === false) {
            self::fail('Could not create a temporary database file.');
        }
        self::$databaseFile = $databaseFile;
        self::$hook = new RehashRaceHook();

        parent::setUpBeforeClass();

        self::registerTestServices(
            new Service(
                identifier: PDO::class,
                class: DatabaseConnection::class,
                parameters: ['dsn' => 'sqlite:' . self::$databaseFile],
            ),
            new Service(
                identifier: UserService::class,
                class: RehashRaceUserService::class,
                parameters: [
                    PDO::class,
                    CaseConverter::class,
                    QueryBuilder::class,
                    EntityAttributeProcessor::class,
                    AuditLogService::class,
                    UserManagementPolicy::class,
                    SessionEntityService::class,
                    self::$hook,
                ],
            ),
            new Service(
                identifier: PasswordService::class,
                parameters: [UserService::class],
            ),
        );
    }

    public static function tearDownAfterClass(): void
    {
        self::$hook->reset();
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
        self::$hook->reset();
    }

    protected function tearDown(): void
    {
        if ($this->secondBuilder !== null) {
            $connection = $this->secondBuilder->getService(PDO::class);
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        }
        $this->secondBuilder = null;
        self::$hook->reset();
        parent::tearDown();
    }

    public function testLegacyRehashCannotRestoreAdministrativeStateOrCreateASession(): void
    {
        $password = 'correct-password-123';
        $legacyHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        $target = $this->createUserFixture(
            'old-login',
            'Old Name',
            AccessLevel::FELLOW,
            password: $legacyHash,
        );
        $administrator = $this->createUserFixture(
            'rehash-race-administrator',
            'Rehash Race Administrator',
            AccessLevel::ADMIN,
        );
        $targetId = IdTestUtils::requireId($target->getId());
        $administratorId = IdTestUtils::requireId($administrator->getId());

        $this->secondBuilder = $this->createSecondBuilder();
        $secondUsers = $this->secondBuilder->getService(UserService::class);
        self::assertInstanceOf(UserService::class, $secondUsers);
        $hookRan = false;
        self::$hook->setBeforePasswordUpdate(function (int $id, string $expectedPassword) use (
            $targetId,
            $administratorId,
            $legacyHash,
            $secondUsers,
            &$hookRan,
        ): void {
            if ($id !== $targetId || $expectedPassword !== $legacyHash) {
                return;
            }
            $updated = $secondUsers->updateUser(
                $targetId,
                'New Name',
                AccessLevel::NOVICE,
                $administratorId,
                'new-login',
                'disabled',
            );
            self::assertNotNull($updated);
            $hookRan = true;
        });

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: ['loginName' => 'old-login', 'password' => $password],
            clientAddress: '203.0.113.106',
        ));

        self::assertTrue($hookRan, 'The administrative update must run during the legacy rehash.');
        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        self::assertNull($response->getContent());
        self::assertNull($this->sessionService->getUserData());

        $final = $secondUsers->findOneById($targetId);
        self::assertNotNull($final);
        self::assertSame('new-login', $final->getLoginName());
        self::assertSame('New Name', $final->getDisplayName());
        self::assertSame('disabled', $final->getState());
        self::assertSame(AccessLevel::NOVICE, $final->getAccessLevel());
        self::assertTrue(password_verify($password, $final->getPassword()));
        self::assertGreaterThan(4, password_get_info($final->getPassword())['options']['cost'] ?? 0);
        self::assertNull($final->getLastLoginDate());
    }

    private function createSecondBuilder(): ServiceBuilder
    {
        $configuration = new CoreServiceConfiguration();
        $configuration->addService(
            new Service(
                identifier: PDO::class,
                class: DatabaseConnection::class,
                parameters: ['dsn' => 'sqlite:' . self::$databaseFile],
            ),
            true,
        );

        return new ServiceBuilder($configuration, new ServiceRegistry());
    }
}

final class RehashRaceHook
{
    private ?Closure $beforePasswordUpdate = null;

    public function setBeforePasswordUpdate(?Closure $callback): void
    {
        $this->beforePasswordUpdate = $callback;
    }

    public function runBeforePasswordUpdate(int $id, string $expectedPassword): void
    {
        $callback = $this->beforePasswordUpdate;
        $this->beforePasswordUpdate = null;
        if ($callback !== null) {
            $callback($id, $expectedPassword);
        }
    }

    public function reset(): void
    {
        $this->beforePasswordUpdate = null;
    }
}

readonly class RehashRaceUserService extends UserService
{
    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        AuditLogService $auditLogService,
        UserManagementPolicy $userManagementPolicy,
        SessionEntityService $sessionEntityService,
        private RehashRaceHook $hook,
    ) {
        parent::__construct(
            $pdo,
            $caseConverter,
            $queryBuilder,
            $entityAttributeProcessor,
            $auditLogService,
            $userManagementPolicy,
            $sessionEntityService,
        );
    }

    public function updatePassword(int $id, string $newPassword, string $expectedPassword): bool
    {
        $this->hook->runBeforePasswordUpdate($id, $expectedPassword);
        return parent::updatePassword($id, $newPassword, $expectedPassword);
    }
}

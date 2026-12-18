<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use Closure;
use PDO;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\DB\ProjectMemberEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\Exception\ProjectForbiddenException;
use SmolCms\Service\Project\ProjectAccessService;
use SmolCms\Service\Project\ProjectService;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\UserFixtureTrait;

/**
 * Exercises ownership transfer with independent SQLite connections. The hook
 * runs the competing transfer at the same pre-transaction point as the report's
 * deterministic pause, without touching a deployed database.
 */
class ProjectOwnershipTransferRaceTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    private static string $databaseFile;
    private static ProjectTransferRaceHook $hook;

    #[Autowire]
    private ProjectService $projectService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private ProjectEntityService $projectEntityService;

    private ?DatabaseConnection $secondConnection = null;
    private ?ServiceBuilder $secondBuilder = null;

    public static function setUpBeforeClass(): void
    {
        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            self::fail('HOME must be set for the isolated race-test database.');
        }
        $scratchDirectory = $home . '/tmp';
        if (!is_dir($scratchDirectory)) {
            mkdir($scratchDirectory, 0777, true);
        }
        $databaseFile = tempnam($scratchDirectory, 'smolcms-project-transfer-race-');
        if ($databaseFile === false) {
            self::fail('Could not create a temporary database file.');
        }
        self::$databaseFile = $databaseFile;
        self::$hook = new ProjectTransferRaceHook();

        parent::setUpBeforeClass();

        self::registerTestServices(
            new Service(
                identifier: PDO::class,
                class: DatabaseConnection::class,
                parameters: ['dsn' => 'sqlite:' . self::$databaseFile],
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
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        if ($this->secondConnection?->inTransaction()) {
            $this->secondConnection->rollBack();
        }
        $this->secondBuilder = null;
        $this->secondConnection = null;
        self::$hook->reset();
        parent::tearDown();
    }

    public function testStaleFormerOwnerCannotTransferAfterCompetingTransfer(): void
    {
        $ownerA = $this->createUserFixture('transfer-race-a', 'Transfer Race A');
        $ownerB = $this->createUserFixture('transfer-race-b', 'Transfer Race B');
        $ownerC = $this->createUserFixture('transfer-race-c', 'Transfer Race C');
        $ownerAId = IdTestUtils::requireId($ownerA->getId());
        $ownerBId = IdTestUtils::requireId($ownerB->getId());
        $ownerCId = IdTestUtils::requireId($ownerC->getId());
        $project = $this->createProjectFixture($ownerAId, 'RACE');
        $projectId = IdTestUtils::requireId($project['project']->getId());
        $this->addProjectMemberFixture($projectId, $ownerBId);

        $secondProjects = $this->createSecondProjectService();
        $hookRan = false;
        $transactionsClosedAtPause = false;
        $freshRequestDenied = false;
        self::$hook->setAfterUserLookup(function (int $userId) use (
            $ownerAId,
            $ownerBId,
            $ownerCId,
            $projectId,
            &$hookRan,
            &$transactionsClosedAtPause,
            &$freshRequestDenied,
        ): void {
            if ($userId !== $ownerCId) {
                return;
            }
            $hookRan = true;
            $transactionsClosedAtPause = !$this->pdo->inTransaction()
                && !$this->secondConnection?->inTransaction();

            // This commits on the first connection while the second request is
            // still between its initial authorization and its write transaction.
            $this->projectService->transferOwnership($ownerAId, $projectId, $ownerBId);
            self::assertSame(
                ['ownerId' => $ownerBId, 'memberIds' => [$ownerAId]],
                $this->readProjectState($this->pdo, $projectId),
            );

            try {
                $this->projectService->transferOwnership($ownerAId, $projectId, $ownerCId);
                self::fail('A fresh former-owner transfer unexpectedly succeeded.');
            } catch (ProjectForbiddenException) {
                $freshRequestDenied = true;
            }
        });

        $staleRequestDenied = false;
        try {
            $secondProjects->transferOwnership($ownerAId, $projectId, $ownerCId);
        } catch (ProjectForbiddenException) {
            $staleRequestDenied = true;
        } finally {
            if ($this->secondConnection?->inTransaction()) {
                $this->secondConnection->rollBack();
            }
        }

        self::assertTrue($hookRan, 'The deterministic pre-transaction hook must run.');
        self::assertTrue($transactionsClosedAtPause, 'The pause must precede both write transactions.');
        self::assertTrue($freshRequestDenied, 'The fresh former-owner request must be denied.');
        self::assertTrue($staleRequestDenied, 'The already-authorized stale request must be denied.');
        self::assertFalse($this->secondConnection?->inTransaction());

        $verifier = new DatabaseConnection('sqlite:' . self::$databaseFile);
        self::assertSame(
            ['ownerId' => $ownerBId, 'memberIds' => [$ownerAId]],
            $this->readProjectState($verifier, $projectId),
            'A third connection must verify that the stale request changed nothing.',
        );
        self::assertSame(
            $ownerBId,
            $this->projectService->getProjectDetail($ownerBId, $projectId)['project']['owner']['id'],
        );
        unset($verifier);
    }

    public function testOwnerCompareAndUpdateRejectsStaleExpectedOwner(): void
    {
        $ownerA = $this->createUserFixture('transfer-cas-a', 'Transfer CAS A');
        $ownerB = $this->createUserFixture('transfer-cas-b', 'Transfer CAS B');
        $ownerC = $this->createUserFixture('transfer-cas-c', 'Transfer CAS C');
        $ownerAId = IdTestUtils::requireId($ownerA->getId());
        $ownerBId = IdTestUtils::requireId($ownerB->getId());
        $ownerCId = IdTestUtils::requireId($ownerC->getId());
        $project = $this->createProjectFixture($ownerAId, 'CAS');
        $projectId = IdTestUtils::requireId($project['project']->getId());

        self::assertFalse($this->projectEntityService->transferOwner($projectId, $ownerBId, $ownerCId));
        self::assertSame($ownerAId, $this->projectEntityService->findOneById($projectId)?->getOwnerId());
        self::assertTrue($this->projectEntityService->transferOwner($projectId, $ownerAId, $ownerBId));
        self::assertSame($ownerBId, $this->projectEntityService->findOneById($projectId)?->getOwnerId());
    }

    public function testSerialAndReverseOrderTransfersPreserveMembershipControls(): void
    {
        $ownerA = $this->createUserFixture('transfer-serial-a', 'Transfer Serial A');
        $ownerB = $this->createUserFixture('transfer-serial-b', 'Transfer Serial B');
        $ownerC = $this->createUserFixture('transfer-serial-c', 'Transfer Serial C');
        $ownerAId = IdTestUtils::requireId($ownerA->getId());
        $ownerBId = IdTestUtils::requireId($ownerB->getId());
        $ownerCId = IdTestUtils::requireId($ownerC->getId());

        $serial = $this->createProjectFixture($ownerAId, 'SER');
        $serialProjectId = IdTestUtils::requireId($serial['project']->getId());
        $this->addProjectMemberFixture($serialProjectId, $ownerBId);
        $this->projectService->transferOwnership($ownerAId, $serialProjectId, $ownerBId);
        $this->projectService->transferOwnership($ownerBId, $serialProjectId, $ownerCId);

        $reverse = $this->createProjectFixture($ownerAId, 'REV');
        $reverseProjectId = IdTestUtils::requireId($reverse['project']->getId());
        $this->addProjectMemberFixture($reverseProjectId, $ownerBId);
        $this->projectService->transferOwnership($ownerAId, $reverseProjectId, $ownerCId);
        $reverseState = ['ownerId' => $ownerCId, 'memberIds' => [$ownerAId, $ownerBId]];
        $this->assertThrows(
            ProjectForbiddenException::class,
            fn() => $this->projectService->transferOwnership($ownerAId, $reverseProjectId, $ownerBId),
        );

        $verifier = new DatabaseConnection('sqlite:' . self::$databaseFile);
        self::assertSame(
            ['ownerId' => $ownerCId, 'memberIds' => [$ownerAId, $ownerBId]],
            $this->readProjectState($verifier, $serialProjectId),
        );
        self::assertSame($reverseState, $this->readProjectState($verifier, $reverseProjectId));
        unset($verifier);
    }

    private function createSecondProjectService(): ProjectService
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
        $configuration->addService(
            new Service(
                identifier: ProjectAccessService::class,
                class: ProjectTransferPausingAccessService::class,
                parameters: [
                    ProjectEntityService::class,
                    ProjectMemberEntityService::class,
                    UserService::class,
                    self::$hook,
                ],
            ),
            true,
        );
        $this->secondBuilder = new ServiceBuilder($configuration, new ServiceRegistry());
        $this->secondConnection = $this->secondBuilder->getService(PDO::class);

        return $this->secondBuilder->getService(ProjectService::class);
    }

    /** @return array{ownerId: int, memberIds: list<int>} */
    private function readProjectState(PDO $connection, int $projectId): array
    {
        $statement = $connection->prepare('SELECT owner_id FROM project WHERE id = :id');
        $statement->execute(['id' => $projectId]);
        $ownerId = (int)$statement->fetchColumn();
        $statement = $connection->prepare(
            'SELECT user_id FROM project_member WHERE project_id = :id ORDER BY user_id',
        );
        $statement->execute(['id' => $projectId]);

        return [
            'ownerId' => $ownerId,
            'memberIds' => array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)),
        ];
    }
}

final class ProjectTransferRaceHook
{
    private ?Closure $afterUserLookup = null;

    public function setAfterUserLookup(?Closure $callback): void
    {
        $this->afterUserLookup = $callback;
    }

    public function runAfterUserLookup(int $userId): void
    {
        $callback = $this->afterUserLookup;
        $this->afterUserLookup = null;
        if ($callback !== null) {
            $callback($userId);
        }
    }

    public function reset(): void
    {
        $this->afterUserLookup = null;
    }
}

readonly class ProjectTransferPausingAccessService extends ProjectAccessService
{
    public function __construct(
        ProjectEntityService $projectEntityService,
        ProjectMemberEntityService $projectMemberEntityService,
        UserService $userService,
        private ProjectTransferRaceHook $hook,
    ) {
        parent::__construct($projectEntityService, $projectMemberEntityService, $userService);
    }

    public function userById(int $userId): ?UserEntity
    {
        $user = parent::userById($userId);
        $this->hook->runAfterUserLookup($userId);
        return $user;
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use Closure;
use PDO;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Data\Persistence\ProjectEntity;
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

/** Isolated two-connection coverage for field-scoped project renames. */
class ProjectRenameRaceTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    private static string $databaseFile;
    private static ProjectRenameRaceHook $hook;

    #[Autowire]
    private ProjectService $projectService;

    #[Autowire]
    private PDO $pdo;

    private ?DatabaseConnection $secondConnection = null;
    private ?ServiceBuilder $secondBuilder = null;

    public static function setUpBeforeClass(): void
    {
        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            self::fail('HOME must be set for the isolated rename-test database.');
        }
        $scratchDirectory = $home . '/tmp';
        if (!is_dir($scratchDirectory)) {
            mkdir($scratchDirectory, 0777, true);
        }
        $databaseFile = tempnam($scratchDirectory, 'smolcms-project-rename-race-');
        if ($databaseFile === false) {
            self::fail('Could not create a temporary database file.');
        }
        self::$databaseFile = $databaseFile;
        self::$hook = new ProjectRenameRaceHook();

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

    public function testPausedMemberRenameCannotRevertOwnershipTransfer(): void
    {
        $ownerA = $this->createUserFixture('rename-race-a', 'Rename Race A');
        $member = $this->createUserFixture('rename-race-m', 'Rename Race Member');
        $ownerB = $this->createUserFixture('rename-race-b', 'Rename Race B');
        $ownerAId = IdTestUtils::requireId($ownerA->getId());
        $memberId = IdTestUtils::requireId($member->getId());
        $ownerBId = IdTestUtils::requireId($ownerB->getId());
        $project = $this->createProjectFixture($ownerAId, 'REN', name: 'Original project');
        $projectId = IdTestUtils::requireId($project['project']->getId());
        $this->addProjectMemberFixture($projectId, $memberId);
        $secondProjects = $this->createSecondProjectService();

        $hookRan = false;
        $transactionsClosedAtPause = false;
        self::$hook->setAfterVisibility(function (ProjectEntity $project, int $userId) use (
            $ownerAId,
            $ownerBId,
            $memberId,
            $projectId,
            &$hookRan,
            &$transactionsClosedAtPause,
        ): void {
            if ($userId !== $memberId || $project->getOwnerId() !== $ownerAId) {
                return;
            }
            $hookRan = true;
            $transactionsClosedAtPause = !$this->pdo->inTransaction()
                && !$this->secondConnection?->inTransaction();
            $this->projectService->transferOwnership($ownerAId, $projectId, $ownerBId);
            self::assertSame(
                [
                    'name' => 'Original project',
                    'ownerId' => $ownerBId,
                    'nextTaskNumber' => 1,
                    'memberIds' => [$ownerAId, $memberId],
                ],
                $this->readProjectState($this->pdo, $projectId),
            );
        });

        $renamed = $this->renameWithSecondConnection(
            $secondProjects,
            $memberId,
            $projectId,
            'Member rename',
        );

        self::assertTrue($hookRan, 'The visibility hook must pause the staged rename.');
        self::assertTrue($transactionsClosedAtPause, 'The pause must precede both write transactions.');
        self::assertNotNull($renamed);
        self::assertSame('Member rename', $renamed['project']['name']);
        self::assertFalse($renamed['isOwner']);

        $verifier = new DatabaseConnection('sqlite:' . self::$databaseFile);
        self::assertSame(
            [
                'name' => 'Member rename',
                'ownerId' => $ownerBId,
                'nextTaskNumber' => 1,
                'memberIds' => [$ownerAId, $memberId],
            ],
            $this->readProjectState($verifier, $projectId),
        );
        self::assertSame(
            $ownerBId,
            $this->projectService->getProjectDetail($ownerBId, $projectId)['project']['owner']['id'],
        );
        self::assertFalse(
            $this->projectService->getProjectDetail($ownerAId, $projectId)['isOwner'],
        );
        $this->assertThrows(
            ProjectForbiddenException::class,
            fn() => $this->projectService->transferOwnership($memberId, $projectId, $ownerAId),
        );
        unset($verifier);
    }

    public function testPausedTransferPreservesConcurrentRename(): void
    {
        $ownerA = $this->createUserFixture('rename-transfer-a', 'Rename Transfer A');
        $member = $this->createUserFixture('rename-transfer-m', 'Rename Transfer Member');
        $ownerB = $this->createUserFixture('rename-transfer-b', 'Rename Transfer B');
        $ownerAId = IdTestUtils::requireId($ownerA->getId());
        $memberId = IdTestUtils::requireId($member->getId());
        $ownerBId = IdTestUtils::requireId($ownerB->getId());
        $project = $this->createProjectFixture($ownerAId, 'TRN', name: 'Original project');
        $projectId = IdTestUtils::requireId($project['project']->getId());
        $this->addProjectMemberFixture($projectId, $memberId);
        $secondProjects = $this->createSecondProjectService();

        $hookRan = false;
        self::$hook->setAfterVisibility(function (ProjectEntity $project, int $userId) use (
            $ownerAId,
            $memberId,
            $projectId,
            &$hookRan,
        ): void {
            if ($userId !== $ownerAId || $project->getOwnerId() !== $ownerAId) {
                return;
            }
            $hookRan = true;
            self::assertFalse($this->pdo->inTransaction());
            self::assertFalse($this->secondConnection?->inTransaction());
            $this->projectService->renameProject($memberId, $projectId, 'Rename during transfer');
            self::assertSame(
                [
                    'name' => 'Rename during transfer',
                    'ownerId' => $ownerAId,
                    'nextTaskNumber' => 1,
                    'memberIds' => [$memberId],
                ],
                $this->readProjectState($this->pdo, $projectId),
            );
        });

        try {
            $transferred = $secondProjects->transferOwnership($ownerAId, $projectId, $ownerBId);
        } finally {
            if ($this->secondConnection?->inTransaction()) {
                $this->secondConnection->rollBack();
            }
        }

        self::assertTrue($hookRan);
        self::assertSame('Rename during transfer', $transferred['project']['name']);
        $verifier = new DatabaseConnection('sqlite:' . self::$databaseFile);
        self::assertSame(
            [
                'name' => 'Rename during transfer',
                'ownerId' => $ownerBId,
                'nextTaskNumber' => 1,
                'memberIds' => [$ownerAId, $memberId],
            ],
            $this->readProjectState($verifier, $projectId),
        );
        unset($verifier);
    }

    public function testFormerOwnerStagedRenamesCannotRecaptureSuccessiveOwners(): void
    {
        $ownerA = $this->createUserFixture('rename-former-a', 'Rename Former A');
        $member = $this->createUserFixture('rename-former-m', 'Rename Former Member');
        $ownerB = $this->createUserFixture('rename-former-b', 'Rename Former B');
        $ownerC = $this->createUserFixture('rename-former-c', 'Rename Former C');
        $ownerD = $this->createUserFixture('rename-former-d', 'Rename Former D');
        $ownerAId = IdTestUtils::requireId($ownerA->getId());
        $memberId = IdTestUtils::requireId($member->getId());
        $ownerBId = IdTestUtils::requireId($ownerB->getId());
        $ownerCId = IdTestUtils::requireId($ownerC->getId());
        $ownerDId = IdTestUtils::requireId($ownerD->getId());
        $project = $this->createProjectFixture($ownerAId, 'REF', name: 'Original project');
        $projectId = IdTestUtils::requireId($project['project']->getId());
        $this->addProjectMemberFixture($projectId, $memberId);
        $secondProjects = $this->createSecondProjectService();

        $firstHookRan = false;
        self::$hook->setAfterVisibility(function (ProjectEntity $project, int $userId) use (
            $ownerAId,
            $ownerBId,
            $projectId,
            &$firstHookRan,
        ): void {
            if ($userId !== $ownerAId || $project->getOwnerId() !== $ownerAId) {
                return;
            }
            $firstHookRan = true;
            $this->projectService->transferOwnership($ownerAId, $projectId, $ownerBId);
        });
        $this->renameWithSecondConnection($secondProjects, $ownerAId, $projectId, 'Former owner rename');
        self::assertTrue($firstHookRan);
        $this->assertThrows(
            ProjectForbiddenException::class,
            fn() => $this->projectService->transferOwnership($ownerAId, $projectId, $ownerCId),
        );

        $secondHookRan = false;
        self::$hook->setAfterVisibility(function (ProjectEntity $project, int $userId) use (
            $ownerAId,
            $ownerBId,
            $ownerCId,
            $projectId,
            &$secondHookRan,
        ): void {
            if ($userId !== $ownerAId || $project->getOwnerId() !== $ownerBId) {
                return;
            }
            $secondHookRan = true;
            $this->projectService->transferOwnership($ownerBId, $projectId, $ownerCId);
        });
        $this->renameWithSecondConnection($secondProjects, $ownerAId, $projectId, 'Second staged rename');
        self::assertTrue($secondHookRan);
        $this->assertThrows(
            ProjectForbiddenException::class,
            fn() => $this->projectService->transferOwnership($ownerAId, $projectId, $ownerDId),
        );

        $verifier = new DatabaseConnection('sqlite:' . self::$databaseFile);
        self::assertSame(
            [
                'name' => 'Second staged rename',
                'ownerId' => $ownerCId,
                'nextTaskNumber' => 1,
                'memberIds' => [$ownerAId, $memberId, $ownerBId],
            ],
            $this->readProjectState($verifier, $projectId),
        );
        self::assertFalse(
            $this->projectService->getProjectDetail($ownerAId, $projectId)['isOwner'],
        );
        self::assertSame(
            $ownerCId,
            $this->projectService->getProjectDetail($ownerBId, $projectId)['project']['owner']['id'],
        );
        unset($verifier);
    }

    public function testSerialRenameAndTransferOrdersPreserveNameAndOwner(): void
    {
        $ownerA = $this->createUserFixture('rename-serial-a', 'Rename Serial A');
        $member = $this->createUserFixture('rename-serial-m', 'Rename Serial Member');
        $ownerB = $this->createUserFixture('rename-serial-b', 'Rename Serial B');
        $ownerAId = IdTestUtils::requireId($ownerA->getId());
        $memberId = IdTestUtils::requireId($member->getId());
        $ownerBId = IdTestUtils::requireId($ownerB->getId());

        $renameFirst = $this->createProjectFixture($ownerAId, 'RNF', name: 'Original one');
        $renameFirstId = IdTestUtils::requireId($renameFirst['project']->getId());
        $this->addProjectMemberFixture($renameFirstId, $memberId);
        $this->projectService->renameProject($memberId, $renameFirstId, 'Rename first');
        $this->projectService->transferOwnership($ownerAId, $renameFirstId, $ownerBId);

        $transferFirst = $this->createProjectFixture($ownerAId, 'TRF', name: 'Original two');
        $transferFirstId = IdTestUtils::requireId($transferFirst['project']->getId());
        $this->addProjectMemberFixture($transferFirstId, $memberId);
        $this->projectService->transferOwnership($ownerAId, $transferFirstId, $ownerBId);
        $this->projectService->renameProject($memberId, $transferFirstId, 'Transfer first');

        $verifier = new DatabaseConnection('sqlite:' . self::$databaseFile);
        foreach ([
            $renameFirstId => 'Rename first',
            $transferFirstId => 'Transfer first',
        ] as $projectId => $name) {
            self::assertSame(
                [
                    'name' => $name,
                    'ownerId' => $ownerBId,
                    'nextTaskNumber' => 1,
                    'memberIds' => [$ownerAId, $memberId],
                ],
                $this->readProjectState($verifier, $projectId),
            );
        }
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
                class: ProjectRenamePausingAccessService::class,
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

    private function renameWithSecondConnection(
        ProjectService $projectService,
        int $actorId,
        int $projectId,
        string $name,
    ): ?array {
        try {
            return $projectService->renameProject($actorId, $projectId, $name);
        } finally {
            if ($this->secondConnection?->inTransaction()) {
                $this->secondConnection->rollBack();
            }
        }
    }

    /** @return array{name: string, ownerId: int, nextTaskNumber: int, memberIds: list<int>} */
    private function readProjectState(PDO $connection, int $projectId): array
    {
        $statement = $connection->prepare(
            'SELECT name, owner_id, next_task_number FROM project WHERE id = :id',
        );
        $statement->execute(['id' => $projectId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            self::fail('The project row must exist.');
        }
        $statement = $connection->prepare(
            'SELECT user_id FROM project_member WHERE project_id = :id ORDER BY user_id',
        );
        $statement->execute(['id' => $projectId]);

        return [
            'name' => $row['name'],
            'ownerId' => (int)$row['owner_id'],
            'nextTaskNumber' => (int)$row['next_task_number'],
            'memberIds' => array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)),
        ];
    }
}

final class ProjectRenameRaceHook
{
    private ?Closure $afterVisibility = null;

    public function setAfterVisibility(?Closure $callback): void
    {
        $this->afterVisibility = $callback;
    }

    public function runAfterVisibility(ProjectEntity $project, int $userId): void
    {
        $callback = $this->afterVisibility;
        $this->afterVisibility = null;
        if ($callback !== null) {
            $callback($project, $userId);
        }
    }

    public function reset(): void
    {
        $this->afterVisibility = null;
    }
}

readonly class ProjectRenamePausingAccessService extends ProjectAccessService
{
    public function __construct(
        ProjectEntityService $projectEntityService,
        ProjectMemberEntityService $projectMemberEntityService,
        UserService $userService,
        private ProjectRenameRaceHook $hook,
    ) {
        parent::__construct($projectEntityService, $projectMemberEntityService, $userService);
    }

    public function isVisible(ProjectEntity $project, int $userId): bool
    {
        $visible = parent::isVisible($project, $userId);
        $this->hook->runAfterVisibility($project, $userId);
        return $visible;
    }
}

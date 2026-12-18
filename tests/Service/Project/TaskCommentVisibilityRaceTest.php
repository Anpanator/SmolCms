<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use Closure;
use PDO;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\ProjectMemberEntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\TaskCommentEntityService;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\UserFixtureTrait;

/** Two-connection regression coverage for comment-list visibility. */
class TaskCommentVisibilityRaceTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    private static string $databaseFile;
    private static ProjectCommentVisibilityHook $hook;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private TaskCommentService $taskCommentService;

    #[Autowire]
    private TaskCommentEntityService $taskCommentEntityService;

    #[Autowire]
    private ProjectMemberEntityService $projectMemberEntityService;

    private ?DatabaseConnection $secondConnection = null;
    private ?ServiceBuilder $secondBuilder = null;

    public static function setUpBeforeClass(): void
    {
        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            self::fail('HOME must be set for the isolated comment-race database.');
        }
        $scratchDirectory = $home . '/tmp';
        if (!is_dir($scratchDirectory)) {
            mkdir($scratchDirectory, 0777, true);
        }
        $databaseFile = tempnam($scratchDirectory, 'smolcms-comment-visibility-race-');
        if ($databaseFile === false) {
            self::fail('Could not create a temporary database file.');
        }
        self::$databaseFile = $databaseFile;
        self::$hook = new ProjectCommentVisibilityHook();

        parent::setUpBeforeClass();

        self::registerTestServices(
            new Service(
                identifier: PDO::class,
                class: DatabaseConnection::class,
                parameters: ['dsn' => 'sqlite:' . self::$databaseFile],
            ),
            new Service(
                identifier: TaskCommentEntityService::class,
                class: ProjectCommentVisibilityEntityService::class,
                parameters: [
                    PDO::class,
                    CaseConverter::class,
                    QueryBuilder::class,
                    EntityAttributeProcessor::class,
                    self::$hook,
                ],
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

    public function testPostRevocationMarkerIsNotReturnedToRemovedMember(): void
    {
        $owner = $this->createUserFixture('comment-race-owner', 'Comment Race Owner');
        $member = $this->createUserFixture('comment-race-member', 'Comment Race Member');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $memberId = IdTestUtils::requireId($member->getId());
        $project = $this->createProjectFixture($ownerId, 'CMR');
        $projectId = IdTestUtils::requireId($project['project']->getId());
        $task = $this->createTaskFixture('Comment visibility task', 5);
        $taskId = IdTestUtils::requireId($task->getId());
        $this->addTaskToProjectFixture(
            $projectId,
            $taskId,
            IdTestUtils::requireId($project['states']['TODO']->getId()),
            'CMR-1',
        );
        $this->addProjectMemberFixture($projectId, $memberId);
        $secondary = $this->createSecondGraph();
        $marker = 'POST-REVOCATION-MARKER-' . bin2hex(random_bytes(4));

        $hookRan = false;
        $primaryInTransactionAtPause = null;
        self::$hook->setBeforeFindForTask(function (int $pausedTaskId) use (
            $ownerId,
            $memberId,
            $projectId,
            $taskId,
            $marker,
            $secondary,
            &$hookRan,
            &$primaryInTransactionAtPause,
        ): void {
            if ($pausedTaskId !== $taskId) {
                return;
            }
            $hookRan = true;
            $primaryInTransactionAtPause = $this->pdo->inTransaction();
            self::assertFalse($primaryInTransactionAtPause);
            self::assertSame([], $this->taskCommentEntityService->findForTask($taskId));
            self::assertSame(1, count($this->projectMemberEntityService->findForProject($projectId)));

            self::assertTrue($secondary['projects']->removeMember($ownerId, $projectId, $memberId));
            self::assertNull($this->projectMemberEntityService->findOne($projectId, $memberId));
            self::assertFalse($secondary['tasks']->isTaskVisible($memberId, $taskId));
            self::assertNotNull($secondary['comments']->createComment(
                $ownerId,
                $taskId,
                $marker,
                [
                    'type' => 'options',
                    'options' => [['label' => 'Approve', 'text' => 'Marker decision']],
                ],
            ));
            self::assertNull($this->projectMemberEntityService->findOne($projectId, $memberId));
            self::assertFalse($secondary['tasks']->isTaskVisible($memberId, $taskId));
        });

        $staleResult = $this->taskCommentService->listComments($memberId, $taskId);

        self::assertTrue($hookRan, 'The comment SELECT pause must run.');
        self::assertFalse($primaryInTransactionAtPause);
        self::assertNull($staleResult, 'A removed member must not receive the post-revocation DTO.');
        self::assertNull($this->taskCommentService->listComments($memberId, $taskId));
        self::assertNull($secondary['comments']->listComments($memberId, $taskId));
        self::assertNull($this->projectMemberEntityService->findOne($projectId, $memberId));
        self::assertFalse($secondary['tasks']->isTaskVisible($memberId, $taskId));
        self::assertTrue($secondary['tasks']->isTaskVisible($ownerId, $taskId));

        $ownerComments = $secondary['comments']->listComments($ownerId, $taskId);
        self::assertNotNull($ownerComments);
        self::assertCount(1, $ownerComments);
        self::assertSame($marker, $ownerComments[0]['body']);
        self::assertSame($ownerId, $ownerComments[0]['authorId']);
        self::assertSame('Comment Race Owner', $ownerComments[0]['authorDisplayName']);
        self::assertSame('options', $ownerComments[0]['decision']['type']);
        self::assertSame('Approve', $ownerComments[0]['decision']['options'][0]['label']);
        self::assertCount(1, $this->taskCommentService->listComments($ownerId, $taskId));
    }

    public function testSequentialRevocationControlsRemainConsistent(): void
    {
        $owner = $this->createUserFixture('comment-sequential-owner', 'Comment Sequential Owner');
        $member = $this->createUserFixture('comment-sequential-member', 'Comment Sequential Member');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $memberId = IdTestUtils::requireId($member->getId());
        $project = $this->createProjectFixture($ownerId, 'CMS');
        $projectId = IdTestUtils::requireId($project['project']->getId());
        $task = $this->createTaskFixture('Sequential comment task', 5);
        $taskId = IdTestUtils::requireId($task->getId());
        $this->addTaskToProjectFixture(
            $projectId,
            $taskId,
            IdTestUtils::requireId($project['states']['TODO']->getId()),
            'CMS-1',
        );
        $this->addProjectMemberFixture($projectId, $memberId);
        $secondary = $this->createSecondGraph();

        self::assertNotNull($secondary['comments']->createComment($ownerId, $taskId, 'before-revocation'));
        self::assertCount(1, $this->taskCommentService->listComments($memberId, $taskId));
        self::assertTrue($secondary['projects']->removeMember($ownerId, $projectId, $memberId));
        self::assertNull($this->taskCommentService->listComments($memberId, $taskId));
        self::assertNull($secondary['comments']->listComments($memberId, $taskId));

        self::assertNotNull($secondary['comments']->createComment($ownerId, $taskId, 'after-revocation'));
        self::assertNull($this->taskCommentService->listComments($memberId, $taskId));
        self::assertNull($secondary['comments']->listComments($memberId, $taskId));
        self::assertCount(2, $secondary['comments']->listComments($ownerId, $taskId));
    }

    /** @return array{projects: ProjectService, comments: TaskCommentService, tasks: TaskService} */
    private function createSecondGraph(): array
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
        $this->secondBuilder = new ServiceBuilder($configuration, new ServiceRegistry());
        $this->secondConnection = $this->secondBuilder->getService(PDO::class);

        return [
            'projects' => $this->secondBuilder->getService(ProjectService::class),
            'comments' => $this->secondBuilder->getService(TaskCommentService::class),
            'tasks' => $this->secondBuilder->getService(TaskService::class),
        ];
    }
}

final class ProjectCommentVisibilityHook
{
    private ?Closure $beforeFindForTask = null;

    public function setBeforeFindForTask(?Closure $callback): void
    {
        $this->beforeFindForTask = $callback;
    }

    public function runBeforeFindForTask(int $taskId): void
    {
        $callback = $this->beforeFindForTask;
        $this->beforeFindForTask = null;
        if ($callback !== null) {
            $callback($taskId);
        }
    }

    public function reset(): void
    {
        $this->beforeFindForTask = null;
    }
}

readonly class ProjectCommentVisibilityEntityService extends TaskCommentEntityService
{
    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private ProjectCommentVisibilityHook $hook,
    ) {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    public function findForTask(int $taskId): array
    {
        $this->hook->runBeforeFindForTask($taskId);
        return parent::findForTask($taskId);
    }
}

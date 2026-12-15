<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use PDO;
use PDOException;
use SmolCms\Data\Business\Service;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\ProjectTaskEntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TestServices\RacingProjectTaskEntityService;
use SmolCms\TestUtils\TestServices\TaskMembershipRaceHook;
use SmolCms\TestUtils\UserFixtureTrait;

/**
 * Two connections against one file-backed SQLite database prove that the
 * last-membership check and the membership delete share the write transaction.
 */
class TaskServiceMembershipRaceTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    private static string $databaseFile;
    private static TaskMembershipRaceHook $hook;

    #[Autowire]
    private TaskService $taskService;

    private DatabaseConnection $writer;
    private ProjectTaskEntityService $writerMembershipService;

    public static function setUpBeforeClass(): void
    {
        $databaseFile = tempnam(sys_get_temp_dir(), 'smolcms-task-membership-race-');
        if ($databaseFile === false) {
            self::fail('Could not create a temporary database file.');
        }
        self::$databaseFile = $databaseFile;
        self::$hook = new TaskMembershipRaceHook();

        parent::setUpBeforeClass();

        self::registerTestServices(
            new Service(
                identifier: PDO::class,
                class: DatabaseConnection::class,
                parameters: ['dsn' => 'sqlite:' . self::$databaseFile],
            ),
            new Service(
                identifier: ProjectTaskEntityService::class,
                class: RacingProjectTaskEntityService::class,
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
        parent::tearDownAfterClass();
        self::$hook->setAfterCountForTask(null);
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
        self::$hook->setAfterCountForTask(null);
        $this->writer = new DatabaseConnection('sqlite:' . self::$databaseFile);
        $this->writer->exec('PRAGMA busy_timeout = 0');
        $caseConverter = new CaseConverter();
        $entityAttributeProcessor = new EntityAttributeProcessor($caseConverter);
        $this->writerMembershipService = new ProjectTaskEntityService(
            $this->writer,
            $caseConverter,
            new QueryBuilder($entityAttributeProcessor),
            $entityAttributeProcessor,
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->writer) && $this->writer->inTransaction()) {
            $this->writer->rollBack();
        }
        unset($this->writerMembershipService, $this->writer);
        self::$hook->setAfterCountForTask(null);
        parent::tearDown();
    }

    public function testConcurrentRemoveProjectKeepsAtLeastOneMembership(): void
    {
        $owner = $this->createUserFixture('membership-race-owner', 'Task Test User');
        $first = $this->createProjectFixture($owner->getId(), 'FST');
        $second = $this->createProjectFixture($owner->getId(), 'SND');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();

        $task = $this->taskService->createTask(
            $owner->getId(),
            'Racing membership task',
            '',
            5,
            [$firstProjectId],
        );
        $taskId = $task['id'];
        $this->taskService->addProject($owner->getId(), $taskId, $secondProjectId);

        $hookRan = false;
        $blocked = false;
        $removedConcurrently = false;
        self::$hook->setAfterCountForTask(function (int $countedTaskId) use (
            $taskId,
            $secondProjectId,
            &$hookRan,
            &$blocked,
            &$removedConcurrently,
        ): void {
            if ($countedTaskId !== $taskId) {
                return;
            }
            $hookRan = true;
            try {
                $removedConcurrently = $this->writerMembershipService->deleteMembership(
                    $secondProjectId,
                    $taskId,
                );
            } catch (PDOException $exception) {
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $blocked = true;
            }
        });

        $detail = $this->taskService->removeProject($owner->getId(), $taskId, $firstProjectId);

        self::assertTrue($hookRan, 'removeProject must count the remaining task memberships.');
        self::assertTrue(
            $blocked,
            'The remaining-membership check and delete must hold the SQLite write lock.',
        );
        self::assertFalse($removedConcurrently);
        self::assertCount(1, $detail['projects']);
        self::assertSame($secondProjectId, $detail['projects'][0]['projectId']);

        $memberships = $this->writerMembershipService->findForTask($taskId);
        self::assertCount(1, $memberships, 'A task must keep at least one project membership.');
        self::assertSame($secondProjectId, $memberships[0]->getProjectId());
        self::assertNotNull($this->taskService->getTask($owner->getId(), $taskId));
        self::assertSame(1, $this->taskService->search($owner->getId(), [])['total']);
    }
}

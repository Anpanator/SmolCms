<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use DateTime;
use PDO;
use PDOException;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\TaskCommentDecisionLimits;
use SmolCms\Data\Persistence\TaskCommentDecisionOptionEntity;
use SmolCms\Exception\ProjectTaskConflictException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\TaskCommentEntityService;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TestServices\RacingTaskCommentEntityService;
use SmolCms\TestUtils\TestServices\TaskCommentDecisionRaceHook;
use SmolCms\TestUtils\UserFixtureTrait;

/**
 * Two connections against one file-backed SQLite database prove that custom
 * decision resolution reads and appends inside its write transaction.
 */
class TaskCommentDecisionRaceTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    private static string $databaseFile;
    private static TaskCommentDecisionRaceHook $hook;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private TaskService $taskService;

    #[Autowire]
    private TaskCommentService $taskCommentService;

    #[Autowire]
    private TaskCommentEntityService $taskCommentEntityService;

    private DatabaseConnection $writer;
    private TaskCommentEntityService $writerCommentService;

    public static function setUpBeforeClass(): void
    {
        $databaseFile = tempnam(sys_get_temp_dir(), 'smolcms-task-comment-decision-race-');
        if ($databaseFile === false) {
            self::fail('Could not create a temporary database file.');
        }
        self::$databaseFile = $databaseFile;
        self::$hook = new TaskCommentDecisionRaceHook();

        parent::setUpBeforeClass();

        self::registerTestServices(
            new Service(
                identifier: PDO::class,
                class: DatabaseConnection::class,
                parameters: ['dsn' => 'sqlite:' . self::$databaseFile],
            ),
            new Service(
                identifier: TaskCommentEntityService::class,
                class: RacingTaskCommentEntityService::class,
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
        self::$hook->reset();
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
        $this->writer = new DatabaseConnection('sqlite:' . self::$databaseFile);
        $this->writer->exec('PRAGMA busy_timeout = 0');
        $caseConverter = new CaseConverter();
        $entityAttributeProcessor = new EntityAttributeProcessor($caseConverter);
        $this->writerCommentService = new TaskCommentEntityService(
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
        unset($this->writerCommentService, $this->writer);
        self::$hook->reset();
        parent::tearDown();
    }

    public function testCustomResolutionReadsAndAppendsInsideTheWriteTransaction(): void
    {
        $owner = $this->createUserFixture('decision-race-custom-owner', 'Decision Race Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'DCR');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Decision race task',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];
        $comment = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Choose a plan',
            ['type' => 'simple'],
        );
        self::assertNotNull($comment);
        $decision = $this->taskCommentEntityService->findDecisionForComment($comment['id']);
        self::assertNotNull($decision);

        $reads = [];
        $readInTransaction = [];
        $writerBlocked = false;
        $writerWon = false;
        self::$hook->setAfterRead(function (string $read) use (
            &$reads,
            &$readInTransaction,
            &$writerBlocked,
            &$writerWon,
            $comment,
            $owner,
        ): void {
            $reads[] = $read;
            $readInTransaction[$read] = $this->pdo->inTransaction();
            if ($read !== 'options') {
                return;
            }
            try {
                $this->writer->beginTransaction();
                $this->resolveCustomWithWriter($comment['id'], $owner->getId(), 'Concurrent choice');
                $this->writer->commit();
                $writerWon = true;
            } catch (PDOException $exception) {
                if ($this->writer->inTransaction()) {
                    $this->writer->rollBack();
                }
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $writerBlocked = true;
            }
        });

        $resolved = $this->taskCommentService->resolveDecision(
            $owner->getId(),
            $taskId,
            $comment['id'],
            null,
            'Request choice',
        );

        self::assertNotNull($resolved);
        self::assertSame(['decision', 'options'], $reads);
        self::assertTrue($readInTransaction['decision'], 'The decision must be read inside the write transaction.');
        self::assertTrue($readInTransaction['options'], 'The options must be read inside the write transaction.');
        self::assertTrue(
            $writerBlocked,
            'A concurrent custom resolution must wait for the decision write transaction.',
        );
        self::assertFalse($writerWon);
        self::assertSame('Request choice', $resolved['decision']['options'][2]['text']);
        self::assertCount(3, $resolved['decision']['options']);

        $storedOptions = $this->writerCommentService->findOptionsForDecision((int)$decision->getId());
        self::assertCount(3, $storedOptions);
        self::assertSame('Request choice', $storedOptions[2]->getText());
    }

    public function testLosingCustomResolutionReturnsConflictWithoutAnOrphanOption(): void
    {
        $owner = $this->createUserFixture('decision-race-loser-owner', 'Decision Race Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'DRL');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Decision loser task',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];
        $comment = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Pick a plan',
            ['type' => 'simple'],
        );
        self::assertNotNull($comment);
        $decision = $this->taskCommentEntityService->findDecisionForComment($comment['id']);
        self::assertNotNull($decision);

        $this->writer->beginTransaction();
        $this->resolveCustomWithWriter($comment['id'], $owner->getId(), 'Winning choice');
        $this->writer->commit();

        $this->assertThrows(
            ProjectTaskConflictException::class,
            fn() => $this->taskCommentService->resolveDecision(
                $owner->getId(),
                $taskId,
                $comment['id'],
                null,
                'Losing choice',
            ),
        );

        $storedOptions = $this->writerCommentService->findOptionsForDecision((int)$decision->getId());
        self::assertCount(3, $storedOptions);
        self::assertSame('Winning choice', $storedOptions[2]->getText());
        self::assertNotContains(
            'Losing choice',
            array_map(
                static fn(TaskCommentDecisionOptionEntity $option): ?string => $option->getText(),
                $storedOptions,
            ),
        );
    }

    private function resolveCustomWithWriter(int $commentId, int $actorId, string $text): void
    {
        $decision = $this->writerCommentService->findDecisionForComment($commentId);
        self::assertNotNull($decision);
        $options = $this->writerCommentService->findOptionsForDecision((int)$decision->getId());
        $nextPosition = 0;
        foreach ($options as $option) {
            $nextPosition = max($nextPosition, $option->getPosition() + 1);
        }
        $chosenOption = new TaskCommentDecisionOptionEntity(
            id: null,
            decisionId: (int)$decision->getId(),
            label: TaskCommentDecisionLimits::CUSTOM_LABEL,
            text: $text,
            position: $nextPosition,
        );
        $this->writerCommentService->saveAsNew($chosenOption);
        self::assertTrue($this->writerCommentService->resolveIfUndecided(
            $decision,
            (int)$chosenOption->getId(),
            $actorId,
            new DateTime(),
        ));
    }
}

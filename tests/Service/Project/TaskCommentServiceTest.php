<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use DateTime;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\TaskCommentDecisionLimits;
use SmolCms\Data\Persistence\TaskCommentDecisionOptionEntity;
use SmolCms\Data\Persistence\TaskCommentEntity;
use SmolCms\Exception\ProjectTaskConflictException;
use SmolCms\Exception\ProjectTaskNotFoundException;
use SmolCms\Exception\ProjectTaskValidationException;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\DB\TaskCommentEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\Exception\ProjectForbiddenException;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TestServices\ControllableClock;
use SmolCms\TestUtils\UserFixtureTrait;

class TaskCommentServiceTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    #[Autowire]
    private TaskService $taskService;

    #[Autowire]
    private TaskCommentService $taskCommentService;

    #[Autowire]
    private TaskCommentEntityService $taskCommentEntityService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private Clock $clock;

    private ControllableClock $controllableClock;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::registerTestServices(
            new Service(
                identifier: Clock::class,
                class: ControllableClock::class,
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertInstanceOf(ControllableClock::class, $this->clock);
        $this->controllableClock = $this->clock;
    }

    public function testCreateListUpdateAndDeleteComment(): void
    {
        $owner = $this->createUserFixture('comment-owner', 'Comment Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'CMT');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Commented task',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];

        self::assertSame([], $this->taskCommentService->listComments($owner->getId(), $taskId));

        $comment = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            '  First comment  ',
        );
        self::assertNotNull($comment);
        self::assertSame($taskId, $comment['taskId']);
        self::assertSame($owner->getId(), $comment['authorId']);
        self::assertSame('Comment Owner', $comment['authorDisplayName']);
        self::assertSame('First comment', $comment['body']);
        self::assertFalse($comment['edited']);
        self::assertTrue($comment['canEdit']);
        self::assertTrue($comment['canDelete']);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            $comment['created'],
        );
        self::assertSame($comment['created'], $comment['updated']);

        $listed = $this->taskCommentService->listComments($owner->getId(), $taskId);
        self::assertCount(1, $listed);
        self::assertSame($comment['id'], $listed[0]['id']);

        $updated = $this->taskCommentService->updateComment(
            $owner->getId(),
            $taskId,
            $comment['id'],
            'Updated comment',
        );
        self::assertNotNull($updated);
        self::assertSame('Updated comment', $updated['body']);
        self::assertSame($comment['created'], $updated['created']);
        $listedAfterUpdate = $this->taskCommentService->listComments($owner->getId(), $taskId);
        self::assertNotNull($listedAfterUpdate);
        self::assertCount(1, $listedAfterUpdate);
        self::assertSame($updated, $listedAfterUpdate[0]);

        self::assertTrue($this->taskCommentService->deleteComment(
            $owner->getId(),
            $taskId,
            $comment['id'],
        ));
        self::assertSame([], $this->taskCommentService->listComments($owner->getId(), $taskId));
        self::assertFalse($this->taskCommentService->deleteComment(
            $owner->getId(),
            $taskId,
            $comment['id'],
        ));
    }

    public function testEditedFlagIsDerivedFromPersistedSecondResolutionTimestamps(): void
    {
        $owner = $this->createUserFixture('comment-timestamps-owner', 'Comment Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'EDT');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Timestamp task',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];

        $this->controllableClock->setNow(new DateTime('2026-01-02 03:04:05.100000'));
        $comment = $this->taskCommentService->createComment($owner->getId(), $taskId, 'Original');
        self::assertNotNull($comment);
        self::assertSame('2026-01-02 03:04:05', $comment['created']);
        self::assertSame('2026-01-02 03:04:05', $comment['updated']);
        self::assertFalse($comment['edited']);

        $this->controllableClock->setNow(new DateTime('2026-01-02 03:04:05.900000'));
        $updated = $this->taskCommentService->updateComment(
            $owner->getId(),
            $taskId,
            $comment['id'],
            'Same-second edit',
        );
        self::assertNotNull($updated);
        self::assertSame($comment['created'], $updated['created']);
        self::assertSame($updated['created'], $updated['updated']);
        self::assertFalse($updated['edited']);
        $reloaded = $this->taskCommentService->listComments($owner->getId(), $taskId);
        self::assertNotNull($reloaded);
        self::assertSame($updated, $reloaded[0]);

        $this->controllableClock->setNow(new DateTime('2026-01-02 03:04:06.200000'));
        $later = $this->taskCommentService->updateComment(
            $owner->getId(),
            $taskId,
            $comment['id'],
            'Later-second edit',
        );
        self::assertNotNull($later);
        self::assertSame($comment['created'], $later['created']);
        self::assertSame('2026-01-02 03:04:06', $later['updated']);
        self::assertTrue($later['edited']);
        $reloadedWithLaterEdit = $this->taskCommentService->listComments($owner->getId(), $taskId);
        self::assertNotNull($reloadedWithLaterEdit);
        self::assertSame($later, $reloadedWithLaterEdit[0]);

        $past = new DateTime('2000-01-01 12:00:00.900000');
        $oldComment = new TaskCommentEntity(
            id: null,
            taskId: $taskId,
            authorId: $owner->getId(),
            body: 'Older body',
            created: $past,
            updated: $past,
        );
        $this->taskCommentEntityService->saveAsNew($oldComment);
        $this->controllableClock->setNow(new DateTime('2026-01-02 03:04:07.300000'));
        $oldUpdated = $this->taskCommentService->updateComment(
            $owner->getId(),
            $taskId,
            (int)$oldComment->getId(),
            'Later edit',
        );
        self::assertNotNull($oldUpdated);
        self::assertSame('2000-01-01 12:00:00', $oldUpdated['created']);
        self::assertSame('2026-01-02 03:04:07', $oldUpdated['updated']);
        self::assertTrue($oldUpdated['edited']);
        $reloadedWithOldEdit = $this->taskCommentService->listComments($owner->getId(), $taskId);
        self::assertNotNull($reloadedWithOldEdit);
        self::assertSame($oldUpdated, $reloadedWithOldEdit[1]);
    }

    public function testDecisionTimestampsUseInjectedClock(): void
    {
        $owner = $this->createUserFixture('decision-clock-owner', 'Decision Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'CLK');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Clock decision task',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];

        $this->controllableClock->setNow(new DateTime('2026-02-03 04:05:06.123456'));
        $comment = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Clock decision',
            ['type' => 'simple'],
        );
        self::assertNotNull($comment);
        self::assertSame('2026-02-03 04:05:06', $comment['created']);
        self::assertNull($comment['decision']['decidedAt']);
        $decision = $this->taskCommentEntityService->findDecisionForComment($comment['id']);
        self::assertNotNull($decision);
        self::assertSame(
            '2026-02-03 04:05:06',
            $decision->getCreated()->format(DateTimeFormat::SQL),
        );

        $this->controllableClock->setNow(new DateTime('2026-02-03 04:05:09.654321'));
        $resolved = $this->taskCommentService->resolveDecision(
            $owner->getId(),
            $taskId,
            $comment['id'],
            $comment['decision']['options'][0]['id'],
            null,
        );
        self::assertNotNull($resolved);
        self::assertSame('2026-02-03 04:05:09', $resolved['decision']['decidedAt']);
        $reloaded = $this->taskCommentService->listComments($owner->getId(), $taskId);
        self::assertNotNull($reloaded);
        self::assertSame($resolved, $reloaded[0]);
    }

    public function testAuthorOnlyEditAndDeleteWhileMembersCanReadAndAdd(): void
    {
        $owner = $this->createUserFixture('comment-permission-owner', 'Comment Owner');
        $member = $this->createUserFixture('comment-permission-member', 'Comment Member');
        $stranger = $this->createUserFixture('comment-permission-stranger', 'Comment Stranger');
        $fixture = $this->createProjectFixture($owner->getId(), 'PER');
        $projectId = $fixture['project']->getId();
        $this->addProjectMemberFixture($projectId, $member->getId());
        $task = $this->taskService->createTask($owner->getId(), 'Permission task', '', 5, [$projectId]);
        $taskId = $task['id'];

        $ownerComment = $this->taskCommentService->createComment($owner->getId(), $taskId, 'Owner note');
        self::assertNotNull($ownerComment);

        $memberView = $this->taskCommentService->listComments($member->getId(), $taskId);
        self::assertCount(1, $memberView);
        self::assertFalse($memberView[0]['canEdit']);
        self::assertFalse($memberView[0]['canDelete']);

        $memberComment = $this->taskCommentService->createComment($member->getId(), $taskId, 'Member note');
        self::assertNotNull($memberComment);
        self::assertTrue($memberComment['canEdit']);
        self::assertCount(2, $this->taskCommentService->listComments($owner->getId(), $taskId));

        $this->assertThrows(
            ProjectForbiddenException::class,
            fn() => $this->taskCommentService->updateComment(
                $member->getId(),
                $taskId,
                $ownerComment['id'],
                'Hijacked',
            ),
        );
        $this->assertThrows(
            ProjectForbiddenException::class,
            fn() => $this->taskCommentService->deleteComment(
                $member->getId(),
                $taskId,
                $ownerComment['id'],
            ),
        );

        self::assertNull($this->taskCommentService->listComments($stranger->getId(), $taskId));
        self::assertNull($this->taskCommentService->createComment($stranger->getId(), $taskId, 'Nope'));
        self::assertNull($this->taskCommentService->updateComment(
            $stranger->getId(),
            $taskId,
            $ownerComment['id'],
            'Nope',
        ));
        self::assertFalse($this->taskCommentService->deleteComment(
            $stranger->getId(),
            $taskId,
            $ownerComment['id'],
        ));
    }

    public function testCommentBodyMustBeNonBlankAndWithinTheLengthLimit(): void
    {
        $owner = $this->createUserFixture('comment-validation-owner', 'Comment Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'VAL');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Validation task',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];

        foreach (['', '   ', "\n\t"] as $blankBody) {
            $this->assertThrows(
                ProjectTaskValidationException::class,
                fn() => $this->taskCommentService->createComment($owner->getId(), $taskId, $blankBody),
            );
        }
        $this->assertThrows(
            ProjectTaskValidationException::class,
            fn() => $this->taskCommentService->createComment(
                $owner->getId(),
                $taskId,
                str_repeat('x', TaskCommentService::MAX_BODY_LENGTH + 1),
            ),
        );

        $comment = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            str_repeat('x', TaskCommentService::MAX_BODY_LENGTH),
        );
        self::assertNotNull($comment);
        self::assertSame(TaskCommentService::MAX_BODY_LENGTH, mb_strlen($comment['body']));
    }

    public function testDeletingATaskDeletesItsComments(): void
    {
        $owner = $this->createUserFixture('comment-delete-owner', 'Comment Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'DEL');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Task with comments',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];
        $comment = $this->taskCommentService->createComment($owner->getId(), $taskId, 'Will vanish');
        self::assertNotNull($comment);
        self::assertCount(1, $this->taskCommentEntityService->findForTask($taskId));

        self::assertTrue($this->taskService->deleteTask($owner->getId(), $taskId));
        self::assertSame([], $this->taskCommentEntityService->findForTask($taskId));
    }

    public function testCreateSimpleAndOptionsDecisionsWithListShape(): void
    {
        $owner = $this->createUserFixture('decision-shape-owner', 'Decision Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'DEC');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Decision task',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];

        $ordinary = $this->taskCommentService->createComment($owner->getId(), $taskId, 'Ordinary');
        self::assertNotNull($ordinary);
        self::assertNull($ordinary['decision']);

        $simple = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            '  Should we ship?  ',
            ['type' => 'simple'],
        );
        self::assertNotNull($simple);
        self::assertSame('Should we ship?', $simple['body']);
        self::assertSame('simple', $simple['decision']['type']);
        self::assertSame('undecided', $simple['decision']['status']);
        self::assertTrue($simple['decision']['canDecide']);
        self::assertNull($simple['decision']['chosenOptionId']);
        self::assertNull($simple['decision']['decidedById']);
        self::assertNull($simple['decision']['decidedByDisplayName']);
        self::assertNull($simple['decision']['decidedAt']);
        self::assertSame(
            [
                ['label' => TaskCommentDecisionLimits::APPROVE_LABEL, 'text' => null, 'position' => 0],
                ['label' => TaskCommentDecisionLimits::REJECT_LABEL, 'text' => null, 'position' => 1],
            ],
            array_map(
                static fn(array $option): array => [
                    'label' => $option['label'],
                    'text' => $option['text'],
                    'position' => $option['position'],
                ],
                $simple['decision']['options'],
            ),
        );

        $options = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Pick a plan',
            [
                'type' => 'options',
                'options' => [
                    ['label' => '  Alpha  ', 'text' => '  First plan  '],
                    ['label' => 'Beta', 'text' => 'Second plan'],
                ],
            ],
        );
        self::assertNotNull($options);
        self::assertSame('options', $options['decision']['type']);
        self::assertSame(['Alpha', 'Beta'], array_column($options['decision']['options'], 'label'));
        self::assertSame(['First plan', 'Second plan'], array_column($options['decision']['options'], 'text'));
        self::assertSame([0, 1], array_column($options['decision']['options'], 'position'));

        $listed = $this->taskCommentService->listComments($owner->getId(), $taskId);
        self::assertNotNull($listed);
        self::assertCount(3, $listed);
        self::assertNull($listed[0]['decision']);
        self::assertSame('simple', $listed[1]['decision']['type']);
        self::assertSame('options', $listed[2]['decision']['type']);
    }

    public function testFindTaskIdsWithUnresolvedDecisionsBatchesTasks(): void
    {
        $owner = $this->createUserFixture('decision-batch-owner', 'Decision Batch Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'DBT');
        $projectId = IdTestUtils::requireId($fixture['project']->getId());

        $taskIds = [];
        foreach (['Unresolved', 'Ordinary', 'Resolved'] as $title) {
            $task = $this->taskService->createTask($owner->getId(), $title, '', 5, [$projectId]);
            $taskIds[] = $task['id'];
        }

        self::assertNotNull($this->taskCommentService->createComment(
            $owner->getId(),
            $taskIds[0],
            'Needs a decision',
            ['type' => 'simple'],
        ));
        self::assertNotNull($this->taskCommentService->createComment($owner->getId(), $taskIds[1], 'Just a note'));
        $resolved = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskIds[2],
            'Already decided',
            ['type' => 'simple'],
        );
        self::assertNotNull($resolved);
        self::assertNotNull($this->taskCommentService->resolveDecision(
            $owner->getId(),
            $taskIds[2],
            $resolved['id'],
            $resolved['decision']['options'][0]['id'],
            null,
        ));

        self::assertSame(
            [$taskIds[0]],
            $this->taskCommentEntityService->findTaskIdsWithUnresolvedDecisions($taskIds),
        );
        self::assertSame([], $this->taskCommentEntityService->findTaskIdsWithUnresolvedDecisions([]));
    }

    public function testDecisionCreationValidationBoundaries(): void
    {
        $owner = $this->createUserFixture('decision-validation-owner', 'Decision Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'DVL');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Decision validation task',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];

        $invalidDecisions = [
            [],
            ['type' => ''],
            ['type' => 'unknown'],
            ['type' => 'simple', 'options' => [['label' => 'A', 'text' => 'B']]],
            ['type' => 'options'],
            ['type' => 'options', 'options' => []],
            ['type' => 'options', 'options' => [['label' => 'Only label']]],
            ['type' => 'options', 'options' => [['label' => '', 'text' => 'Text']]],
            ['type' => 'options', 'options' => [['label' => 'Label', 'text' => '   ']]],
            ['type' => 'options', 'options' => [['label' => str_repeat('x', 129), 'text' => 'Text']]],
            ['type' => 'options', 'options' => [['label' => 'Label', 'text' => str_repeat('x', 129)]]],
            ['type' => 'options', 'options' => [
                ['label' => 'Same', 'text' => 'First'],
                ['label' => ' same ', 'text' => 'Second'],
            ]],
            ['type' => 'options', 'options' => array_map(
                static fn(int $index): array => ['label' => 'Label ' . $index, 'text' => 'Text ' . $index],
                range(1, TaskCommentDecisionLimits::MAX_OPTIONS + 1),
            )],
        ];
        foreach ($invalidDecisions as $invalidDecision) {
            $this->assertThrows(
                ProjectTaskValidationException::class,
                fn() => $this->taskCommentService->createComment(
                    $owner->getId(),
                    $taskId,
                    'Invalid decision',
                    $invalidDecision,
                ),
            );
        }

        $boundaryOptions = [];
        foreach (range(1, TaskCommentDecisionLimits::MAX_OPTIONS) as $index) {
            $boundaryOptions[] = [
                'label' => str_pad('Label ' . $index, TaskCommentDecisionLimits::MAX_LABEL_LENGTH, 'x'),
                'text' => str_pad('Text ' . $index, TaskCommentDecisionLimits::MAX_TEXT_LENGTH, 'y'),
            ];
        }
        $created = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Boundary decision',
            ['type' => 'options', 'options' => $boundaryOptions],
        );
        self::assertNotNull($created);
        self::assertCount(TaskCommentDecisionLimits::MAX_OPTIONS, $created['decision']['options']);
        self::assertSame(
            TaskCommentDecisionLimits::MAX_LABEL_LENGTH,
            mb_strlen($created['decision']['options'][0]['label']),
        );
        self::assertSame(
            TaskCommentDecisionLimits::MAX_TEXT_LENGTH,
            mb_strlen($created['decision']['options'][0]['text']),
        );
    }

    public function testAnyVisibleMemberResolvesADecisionOnceWithAnExistingOption(): void
    {
        $owner = $this->createUserFixture('decision-resolve-owner', 'Decision Owner');
        $member = $this->createUserFixture('decision-resolve-member', 'Decision Member');
        $stranger = $this->createUserFixture('decision-resolve-stranger', 'Decision Stranger');
        $fixture = $this->createProjectFixture($owner->getId(), 'DRS');
        $projectId = $fixture['project']->getId();
        $this->addProjectMemberFixture($projectId, $member->getId());
        $task = $this->taskService->createTask($owner->getId(), 'Resolve task', '', 5, [$projectId]);
        $taskId = $task['id'];
        $comment = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Pick one',
            [
                'type' => 'options',
                'options' => [
                    ['label' => 'First', 'text' => 'First option'],
                    ['label' => 'Second', 'text' => 'Second option'],
                ],
            ],
        );
        self::assertNotNull($comment);
        $secondOptionId = $comment['decision']['options'][1]['id'];

        self::assertNull($this->taskCommentService->resolveDecision(
            $stranger->getId(),
            $taskId,
            $comment['id'],
            $secondOptionId,
            null,
        ));

        $resolved = $this->taskCommentService->resolveDecision(
            $member->getId(),
            $taskId,
            $comment['id'],
            $secondOptionId,
            null,
        );
        self::assertNotNull($resolved);
        self::assertSame('decided', $resolved['decision']['status']);
        self::assertFalse($resolved['decision']['canDecide']);
        self::assertSame($secondOptionId, $resolved['decision']['chosenOptionId']);
        self::assertSame($member->getId(), $resolved['decision']['decidedById']);
        self::assertSame('Decision Member', $resolved['decision']['decidedByDisplayName']);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            $resolved['decision']['decidedAt'],
        );
        self::assertCount(2, $resolved['decision']['options']);

        $this->assertThrows(
            ProjectTaskConflictException::class,
            fn() => $this->taskCommentService->resolveDecision(
                $owner->getId(),
                $taskId,
                $comment['id'],
                $comment['decision']['options'][0]['id'],
                null,
            ),
        );
    }

    public function testCustomResolutionAppendsAndChoosesAnOption(): void
    {
        $owner = $this->createUserFixture('decision-custom-owner', 'Decision Owner');
        $member = $this->createUserFixture('decision-custom-member', 'Decision Member');
        $fixture = $this->createProjectFixture($owner->getId(), 'DCS');
        $projectId = $fixture['project']->getId();
        $this->addProjectMemberFixture($projectId, $member->getId());
        $task = $this->taskService->createTask($owner->getId(), 'Custom task', '', 5, [$projectId]);
        $taskId = $task['id'];
        $comment = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Approve or explain',
            ['type' => 'simple'],
        );
        self::assertNotNull($comment);

        $resolved = $this->taskCommentService->resolveDecision(
            $member->getId(),
            $taskId,
            $comment['id'],
            null,
            '  We need another round  ',
        );
        self::assertNotNull($resolved);
        self::assertCount(3, $resolved['decision']['options']);
        $customOption = $resolved['decision']['options'][2];
        self::assertSame(TaskCommentDecisionLimits::CUSTOM_LABEL, $customOption['label']);
        self::assertSame('We need another round', $customOption['text']);
        self::assertSame(2, $customOption['position']);
        self::assertSame($customOption['id'], $resolved['decision']['chosenOptionId']);
        self::assertSame('decided', $resolved['decision']['status']);
    }

    public function testCustomResolutionAppendsAfterHighestExistingOptionPosition(): void
    {
        $owner = $this->createUserFixture('decision-position-owner', 'Decision Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'DPS');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Position task',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];
        $comment = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Pick a position',
            ['type' => 'simple'],
        );
        self::assertNotNull($comment);
        $decision = $this->taskCommentEntityService->findDecisionForComment($comment['id']);
        self::assertNotNull($decision);
        $this->taskCommentEntityService->saveAsNew(new TaskCommentDecisionOptionEntity(
            id: null,
            decisionId: (int)$decision->getId(),
            label: 'Later option',
            text: 'Added at a higher position',
            position: 5,
        ));

        $resolved = $this->taskCommentService->resolveDecision(
            $owner->getId(),
            $taskId,
            $comment['id'],
            null,
            'New direction',
        );
        self::assertNotNull($resolved);
        self::assertSame(
            [0, 1, 5, 6],
            array_column($resolved['decision']['options'], 'position'),
        );
        $customOption = $resolved['decision']['options'][3];
        self::assertSame(TaskCommentDecisionLimits::CUSTOM_LABEL, $customOption['label']);
        self::assertSame('New direction', $customOption['text']);
        self::assertSame(6, $customOption['position']);
        self::assertSame($customOption['id'], $resolved['decision']['chosenOptionId']);
    }

    public function testResolutionRejectsInvalidChoicesAndNonDecisionComments(): void
    {
        $owner = $this->createUserFixture('decision-invalid-owner', 'Decision Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'DIN');
        $projectId = $fixture['project']->getId();
        $task = $this->taskService->createTask($owner->getId(), 'Invalid resolution task', '', 5, [$projectId]);
        $taskId = $task['id'];

        $ordinary = $this->taskCommentService->createComment($owner->getId(), $taskId, 'Not a decision');
        self::assertNotNull($ordinary);
        $this->assertThrows(
            ProjectTaskValidationException::class,
            fn() => $this->taskCommentService->resolveDecision(
                $owner->getId(),
                $taskId,
                $ordinary['id'],
                null,
                'Custom',
            ),
        );

        $first = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'First decision',
            ['type' => 'options', 'options' => [['label' => 'A', 'text' => 'A text']]],
        );
        self::assertNotNull($first);
        $second = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Second decision',
            ['type' => 'options', 'options' => [['label' => 'B', 'text' => 'B text']]],
        );
        self::assertNotNull($second);
        $firstOptionId = $first['decision']['options'][0]['id'];

        foreach ([
            [null, null],
            [$firstOptionId, 'Both'],
            [0, null],
            [999999, null],
            [$second['decision']['options'][0]['id'], null],
            [null, '   '],
            [null, str_repeat('x', TaskCommentDecisionLimits::MAX_CUSTOM_TEXT_LENGTH + 1)],
        ] as [$optionId, $customText]) {
            $this->assertThrows(
                ProjectTaskValidationException::class,
                fn() => $this->taskCommentService->resolveDecision(
                    $owner->getId(),
                    $taskId,
                    $first['id'],
                    $optionId,
                    $customText,
                ),
            );
        }

        self::assertNull($this->taskCommentService->resolveDecision(
            $owner->getId(),
            999999,
            $first['id'],
            $firstOptionId,
            null,
        ));
        $this->assertThrows(
            ProjectTaskNotFoundException::class,
            fn() => $this->taskCommentService->resolveDecision(
                $owner->getId(),
                $taskId,
                999999,
                $firstOptionId,
                null,
            ),
        );
    }

    public function testConditionalResolutionStoresOnlyTheFirstChoice(): void
    {
        $owner = $this->createUserFixture('decision-race-owner', 'Decision Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'DRC');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Race task',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];
        $comment = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Race',
            ['type' => 'simple'],
        );
        self::assertNotNull($comment);
        $decision = $this->taskCommentEntityService->findDecisionForComment($comment['id']);
        self::assertNotNull($decision);
        $optionId = $comment['decision']['options'][0]['id'];
        $decidedAt = new DateTime();

        self::assertTrue($this->taskCommentEntityService->resolveIfUndecided(
            $decision,
            $optionId,
            $owner->getId(),
            $decidedAt,
        ));
        self::assertFalse($this->taskCommentEntityService->resolveIfUndecided(
            $decision,
            $optionId,
            $owner->getId(),
            $decidedAt,
        ));
    }

    public function testEditingKeepsDecisionDataAndDeletingCascadesIt(): void
    {
        $owner = $this->createUserFixture('decision-lifecycle-owner', 'Decision Owner');
        $fixture = $this->createProjectFixture($owner->getId(), 'DLF');
        $task = $this->taskService->createTask(
            $owner->getId(),
            'Lifecycle task',
            '',
            5,
            [$fixture['project']->getId()],
        );
        $taskId = $task['id'];
        $comment = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Original body',
            ['type' => 'options', 'options' => [['label' => 'Keep', 'text' => 'Keep it']]],
        );
        self::assertNotNull($comment);
        $decisionBefore = $comment['decision'];
        $decisionEntity = $this->taskCommentEntityService->findDecisionForComment($comment['id']);
        self::assertNotNull($decisionEntity);

        $updated = $this->taskCommentService->updateComment(
            $owner->getId(),
            $taskId,
            $comment['id'],
            'Updated body',
        );
        self::assertNotNull($updated);
        self::assertSame('Updated body', $updated['body']);
        self::assertSame($decisionBefore, $updated['decision']);

        self::assertTrue($this->taskCommentService->deleteComment(
            $owner->getId(),
            $taskId,
            $comment['id'],
        ));
        self::assertNull($this->taskCommentEntityService->findDecisionForComment($comment['id']));
        self::assertSame(
            [],
            $this->taskCommentEntityService->findOptionsForDecision((int)$decisionEntity->getId()),
        );

        $taskDecision = $this->taskCommentService->createComment(
            $owner->getId(),
            $taskId,
            'Delete with task',
            ['type' => 'simple'],
        );
        self::assertNotNull($taskDecision);
        self::assertTrue($this->taskService->deleteTask($owner->getId(), $taskId));
        self::assertSame([], $this->taskCommentEntityService->findForTask($taskId));
        self::assertNull($this->taskCommentEntityService->findDecisionForComment($taskDecision['id']));
    }
}

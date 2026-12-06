<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use DateTime;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Exception\ProjectTaskValidationException;
use SmolCms\Service\DB\TaskCommentEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\Exception\ProjectForbiddenException;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;

class TaskCommentServiceTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;

    #[Autowire]
    private TaskService $taskService;

    #[Autowire]
    private TaskCommentService $taskCommentService;

    #[Autowire]
    private TaskCommentEntityService $taskCommentEntityService;

    #[Autowire]
    private UserService $userService;

    public function testCreateListUpdateAndDeleteComment(): void
    {
        $owner = $this->createUser('comment-owner', 'Comment Owner');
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
        self::assertTrue($updated['edited']);
        self::assertSame($comment['created'], $updated['created']);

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

    public function testAuthorOnlyEditAndDeleteWhileMembersCanReadAndAdd(): void
    {
        $owner = $this->createUser('comment-permission-owner', 'Comment Owner');
        $member = $this->createUser('comment-permission-member', 'Comment Member');
        $stranger = $this->createUser('comment-permission-stranger', 'Comment Stranger');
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
        $owner = $this->createUser('comment-validation-owner', 'Comment Owner');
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
        $owner = $this->createUser('comment-delete-owner', 'Comment Owner');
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

    private function createUser(string $loginName, string $displayName): UserEntity
    {
        $user = new UserEntity(
            id: null,
            loginName: $loginName . '-' . bin2hex(random_bytes(4)),
            password: $this->hashTestPassword('secure-password-123'),
            displayName: $displayName,
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($user);
        return $user;
    }

    /** @param class-string<\Throwable> $exceptionClass */
    private function assertThrows(string $exceptionClass, callable $operation): void
    {
        try {
            $operation();
        } catch (\Throwable $throwable) {
            self::assertInstanceOf($exceptionClass, $throwable);
            return;
        }
        self::fail("Expected $exceptionClass to be thrown.");
    }
}

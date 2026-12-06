<?php
declare(strict_types=1);

namespace SmolCms\Service\Project;

use DateTime;
use PDO;
use SmolCms\Data\Persistence\TaskCommentEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Exception\ProjectTaskNotFoundException;
use SmolCms\Exception\ProjectTaskValidationException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\TaskCommentEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\Exception\ProjectForbiddenException;

/**
 * Task comments. Any user who can see a task may read and add comments; only
 * the author may edit or delete one.
 */
readonly class TaskCommentService extends EntityService
{
    public const int MAX_BODY_LENGTH = 10000;

    public function __construct(
        PDO                              $pdo,
        CaseConverter                    $caseConverter,
        QueryBuilder                     $queryBuilder,
        EntityAttributeProcessor         $entityAttributeProcessor,
        private TaskService              $taskService,
        private TaskCommentEntityService $taskCommentEntityService,
        private UserService              $userService,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /**
     * @return list<array<string, mixed>>|null Null when the task is missing or invisible.
     */
    public function listComments(int $actorId, int $taskId): ?array
    {
        if ($taskId <= 0 || !$this->taskService->isTaskVisible($actorId, $taskId)) {
            return null;
        }
        $comments = $this->taskCommentEntityService->findForTask($taskId);
        return $this->buildComments($comments, $actorId);
    }

    /**
     * @return array<string, mixed>|null Null when the task is missing or invisible.
     */
    public function createComment(int $actorId, int $taskId, string $body): ?array
    {
        if ($taskId <= 0 || !$this->taskService->isTaskVisible($actorId, $taskId)) {
            return null;
        }
        $body = $this->normalizeBody($body);
        $now = new DateTime();
        $comment = new TaskCommentEntity(
            id: null,
            taskId: $taskId,
            authorId: $actorId,
            body: $body,
            created: $now,
            updated: $now,
        );
        $this->taskCommentEntityService->saveAsNew($comment);

        return $this->buildComments([$comment], $actorId)[0];
    }

    /**
     * @return array<string, mixed>|null Null when the task is missing or invisible.
     */
    public function updateComment(int $actorId, int $taskId, int $commentId, string $body): ?array
    {
        if ($taskId <= 0 || $commentId <= 0 || !$this->taskService->isTaskVisible($actorId, $taskId)) {
            return null;
        }
        $comment = $this->taskCommentEntityService->findOneForTask($taskId, $commentId);
        if ($comment === null) {
            throw new ProjectTaskNotFoundException('Comment not found.');
        }
        if ($comment->getAuthorId() !== $actorId) {
            throw new ProjectForbiddenException('Only the comment author may edit this comment.');
        }

        $comment->setBody($this->normalizeBody($body));
        $comment->setUpdated(new DateTime());
        $this->taskCommentEntityService->update($comment);

        return $this->buildComments([$comment], $actorId)[0];
    }

    /**
     * @return bool False when the task or comment is missing or invisible.
     * @throws ProjectForbiddenException When the actor is not the author.
     */
    public function deleteComment(int $actorId, int $taskId, int $commentId): bool
    {
        if ($taskId <= 0 || $commentId <= 0 || !$this->taskService->isTaskVisible($actorId, $taskId)) {
            return false;
        }
        $comment = $this->taskCommentEntityService->findOneForTask($taskId, $commentId);
        if ($comment === null) {
            return false;
        }
        if ($comment->getAuthorId() !== $actorId) {
            throw new ProjectForbiddenException('Only the comment author may delete this comment.');
        }

        return $this->taskCommentEntityService->deleteOne($taskId, $commentId);
    }

    /**
     * @param list<TaskCommentEntity> $comments
     * @return list<array<string, mixed>>
     */
    private function buildComments(array $comments, int $actorId): array
    {
        $authorIds = array_map(
            static fn(TaskCommentEntity $comment): int => $comment->getAuthorId(),
            $comments,
        );
        $users = $this->userService->findByIds($authorIds);

        return array_map(
            fn(TaskCommentEntity $comment): array => $this->buildComment(
                $comment,
                $actorId,
                $users[$comment->getAuthorId()] ?? null,
            ),
            $comments,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildComment(TaskCommentEntity $comment, int $actorId, ?UserEntity $author): array
    {
        $authorId = $comment->getAuthorId();
        $isAuthor = $authorId === $actorId;

        return [
            'id' => $comment->getId(),
            'taskId' => $comment->getTaskId(),
            'authorId' => $authorId,
            'authorDisplayName' => $author?->getDisplayName() ?? 'Unknown',
            'body' => $comment->getBody(),
            'created' => $comment->getCreated()->format('Y-m-d H:i:s'),
            'updated' => $comment->getUpdated()->format('Y-m-d H:i:s'),
            'edited' => $comment->getUpdated() > $comment->getCreated(),
            'canEdit' => $isAuthor,
            'canDelete' => $isAuthor,
        ];
    }

    private function normalizeBody(string $body): string
    {
        $body = mb_trim($body);
        if ($body === '' || mb_strlen($body) > self::MAX_BODY_LENGTH) {
            throw new ProjectTaskValidationException(
                'Comment body must be between 1 and ' . self::MAX_BODY_LENGTH . ' characters.'
            );
        }
        return $body;
    }
}

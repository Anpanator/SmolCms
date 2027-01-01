<?php
declare(strict_types=1);

namespace SmolCms\Service\Project;

use DateTime;
use InvalidArgumentException;
use PDO;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\TaskCommentDecisionLimits;
use SmolCms\Data\Constant\TaskCommentDecisionType;
use SmolCms\Data\Persistence\TaskCommentDecisionEntity;
use SmolCms\Data\Persistence\TaskCommentDecisionOptionEntity;
use SmolCms\Data\Persistence\TaskCommentEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Project\TaskDecisionPayload;
use SmolCms\Exception\ProjectTaskConflictException;
use SmolCms\Exception\ProjectTaskNotFoundException;
use SmolCms\Exception\ProjectTaskValidationException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\TaskCommentEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\Exception\ProjectForbiddenException;

/**
 * Task comments. Any user who can see a task may read and add comments; only
 * the author may edit or delete one. Decision comments may be resolved once by
 * any user who can see the task.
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
        private Clock                    $clock,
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
        $result = $this->buildComments($comments, $actorId);
        // All comment, author, and decision reads finish before this final
        // authorization check. A revocation during any of them denies the DTO.
        if (!$this->taskService->isTaskVisible($actorId, $taskId)) {
            return null;
        }
        return $result;
    }

    /**
     * @param array<string, mixed>|null $decision
     * @return array<string, mixed>|null Null when the task is missing or invisible.
     */
    public function createComment(int $actorId, int $taskId, string $body, ?array $decision = null): ?array
    {
        if ($taskId <= 0 || !$this->taskService->isTaskVisible($actorId, $taskId)) {
            return null;
        }
        $body = $this->normalizeBody($body);
        $normalizedDecision = $this->normalizeDecision($decision);
        $now = $this->clock->now();
        $comment = new TaskCommentEntity(
            id: null,
            taskId: $taskId,
            authorId: $actorId,
            body: $body,
            created: $now,
            updated: $now,
        );

        if ($normalizedDecision === null) {
            $this->taskCommentEntityService->saveAsNew($comment);
        } else {
            $this->withinTransaction(function () use ($comment, $normalizedDecision, $now): void {
                $this->taskCommentEntityService->saveAsNew($comment);
                $this->saveDecision($comment, $normalizedDecision, $now);
            });
        }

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
        $comment->setUpdated($this->clock->now());
        $this->taskCommentEntityService->update($comment);

        return $this->buildComments([$comment], $actorId)[0];
    }

    /**
     * Resolves a decision exactly once, choosing an existing option or appending
     * and choosing a custom option.
     *
     * @return array<string, mixed>|null Null when the task is missing or invisible.
     * @throws ProjectTaskNotFoundException When the comment does not exist.
     * @throws ProjectTaskValidationException When the comment has no decision or the choice is invalid.
     * @throws ProjectTaskConflictException When another choice already won.
     */
    public function resolveDecision(
        int     $actorId,
        int     $taskId,
        int     $commentId,
        ?int    $optionId,
        ?string $customText,
    ): ?array
    {
        if ($taskId <= 0 || $commentId <= 0 || !$this->taskService->isTaskVisible($actorId, $taskId)) {
            return null;
        }

        return $this->withinTransaction(function () use (
            $actorId,
            $taskId,
            $commentId,
            $optionId,
            $customText,
        ): array {
            $this->requireCommentForTask($taskId, $commentId);
            $decision = $this->requireUndecidedDecision($commentId);
            self::assertValidDecisionChoice($optionId, $customText);
            $chosenOption = $this->resolveChosenOption($decision, $optionId, $customText);
            $this->applyDecisionResolution($decision, $chosenOption, $actorId);
            $resolvedComment = $this->requireCommentForTask($taskId, $commentId);
            return $this->buildComments([$resolvedComment], $actorId)[0];
        });
    }

    private function requireCommentForTask(int $taskId, int $commentId): TaskCommentEntity
    {
        $comment = $this->taskCommentEntityService->findOneForTask($taskId, $commentId);
        if ($comment === null) {
            throw new ProjectTaskNotFoundException('Comment not found.');
        }
        return $comment;
    }

    private function requireUndecidedDecision(int $commentId): TaskCommentDecisionEntity
    {
        $decision = $this->taskCommentEntityService->findDecisionForComment($commentId);
        if ($decision === null) {
            throw new ProjectTaskValidationException('This comment is not a decision.');
        }
        if ($decision->getChosenOptionId() !== null) {
            throw new ProjectTaskConflictException('This decision has already been resolved.');
        }
        return $decision;
    }

    private static function assertValidDecisionChoice(?int $optionId, ?string $customText): void
    {
        if (($optionId !== null) === ($customText !== null)) {
            throw new ProjectTaskValidationException('Provide exactly one of optionId or customText.');
        }
        if ($optionId !== null && $optionId <= 0) {
            throw new ProjectTaskValidationException('Option ID must be positive.');
        }
    }

    private function resolveChosenOption(
        TaskCommentDecisionEntity $decision,
        ?int $optionId,
        ?string $customText,
    ): TaskCommentDecisionOptionEntity {
        if ($optionId !== null) {
            return $this->requireDecisionOption($decision, $optionId);
        }
        return $this->createCustomDecisionOption($decision, $customText);
    }

    private function requireDecisionOption(
        TaskCommentDecisionEntity $decision,
        int $optionId,
    ): TaskCommentDecisionOptionEntity {
        $option = $this->taskCommentEntityService->findOptionForDecision(
            (int)$decision->getId(),
            $optionId,
        );
        if ($option === null) {
            throw new ProjectTaskValidationException('The option does not belong to this decision.');
        }
        return $option;
    }

    private function createCustomDecisionOption(
        TaskCommentDecisionEntity $decision,
        ?string $customText,
    ): TaskCommentDecisionOptionEntity {
        $customText = $this->normalizeCustomDecisionText((string)$customText);
        $decisionId = (int)$decision->getId();
        $options = $this->taskCommentEntityService->findOptionsForDecision($decisionId);
        $chosenOption = new TaskCommentDecisionOptionEntity(
            id: null,
            decisionId: $decisionId,
            label: TaskCommentDecisionLimits::CUSTOM_LABEL,
            text: $customText,
            position: self::nextDecisionOptionPosition($options),
        );
        $this->taskCommentEntityService->saveAsNew($chosenOption);
        return $chosenOption;
    }

    private static function normalizeCustomDecisionText(string $customText): string
    {
        if (!mb_check_encoding($customText, 'UTF-8')) {
            throw new ProjectTaskValidationException('Custom decision text must be valid UTF-8.');
        }
        $customText = mb_trim($customText);
        $length = mb_strlen($customText);
        if ($length < 1 || $length > TaskCommentDecisionLimits::MAX_CUSTOM_TEXT_LENGTH) {
            throw new ProjectTaskValidationException(
                'Custom decision text must be between 1 and '
                . TaskCommentDecisionLimits::MAX_CUSTOM_TEXT_LENGTH . ' characters.'
            );
        }
        return $customText;
    }

    /** @param list<TaskCommentDecisionOptionEntity> $options */
    private static function nextDecisionOptionPosition(array $options): int
    {
        $nextPosition = 0;
        foreach ($options as $existingOption) {
            $nextPosition = max($nextPosition, $existingOption->getPosition() + 1);
        }
        return $nextPosition;
    }

    private function applyDecisionResolution(
        TaskCommentDecisionEntity $decision,
        TaskCommentDecisionOptionEntity $chosenOption,
        int $actorId,
    ): void {
        if (!$this->taskCommentEntityService->resolveIfUndecided(
            $decision,
            (int)$chosenOption->getId(),
            $actorId,
            $this->clock->now(),
        )) {
            throw new ProjectTaskConflictException('This decision has already been resolved.');
        }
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
     * @return array{type: TaskCommentDecisionType, options: list<array{label: string, text: string}>}|null
     * @throws ProjectTaskValidationException
     */
    private function normalizeDecision(?array $decision): ?array
    {
        try {
            return TaskDecisionPayload::parse($decision);
        } catch (InvalidArgumentException $exception) {
            throw new ProjectTaskValidationException($exception->getMessage());
        }
    }

    /**
     * @param array{type: TaskCommentDecisionType, options: list<array{label: string, text: string}>} $decision
     */
    private function saveDecision(TaskCommentEntity $comment, array $decision, DateTime $created): void
    {
        $decisionEntity = new TaskCommentDecisionEntity(
            id: null,
            commentId: (int)$comment->getId(),
            type: $decision['type'],
            chosenOptionId: null,
            decidedById: null,
            decidedAt: null,
            created: $created,
        );
        $this->taskCommentEntityService->saveAsNew($decisionEntity);

        $options = $decision['type'] === TaskCommentDecisionType::SIMPLE
            ? [
                ['label' => TaskCommentDecisionLimits::APPROVE_LABEL, 'text' => null],
                ['label' => TaskCommentDecisionLimits::REJECT_LABEL, 'text' => null],
            ]
            : $decision['options'];

        foreach ($options as $position => $option) {
            $this->taskCommentEntityService->saveAsNew(new TaskCommentDecisionOptionEntity(
                id: null,
                decisionId: (int)$decisionEntity->getId(),
                label: $option['label'],
                text: $option['text'],
                position: $position,
            ));
        }
    }

    /**
     * @param list<TaskCommentEntity> $comments
     * @return list<array<string, mixed>>
     */
    private function buildComments(array $comments, int $actorId): array
    {
        $decisions = $this->taskCommentEntityService->findDecisionsForComments(
            $this->collectCommentIds($comments),
        );
        $options = $this->taskCommentEntityService->findOptionsForDecisions(
            $this->collectDecisionIds($decisions),
        );

        $authorIds = array_map(
            static fn(TaskCommentEntity $comment): int => $comment->getAuthorId(),
            $comments,
        );
        $deciderIds = $this->collectDeciderIds($decisions);
        $users = $this->userService->findByIds(array_merge($authorIds, $deciderIds));

        return $comments
            |> array_map($this->projectComment(?, $actorId, $users, $decisions, $options), ?);
    }

    /**
     * @param list<TaskCommentEntity> $comments
     * @return list<int>
     */
    private function collectCommentIds(array $comments): array
    {
        return $comments
            |> array_map(static fn(TaskCommentEntity $comment): ?int => $comment->getId(), ?)
            |> array_filter(...)
            |> array_values(...);
    }

    /**
     * @param array<int, TaskCommentDecisionEntity> $decisions
     * @return list<int>
     */
    private function collectDecisionIds(array $decisions): array
    {
        return $decisions
            |> array_values(...)
            |> array_map(static fn(TaskCommentDecisionEntity $decision): ?int => $decision->getId(), ?)
            |> array_filter(...)
            |> array_values(...);
    }

    /**
     * @param array<int, TaskCommentDecisionEntity> $decisions
     * @return list<int>
     */
    private function collectDeciderIds(array $decisions): array
    {
        return $decisions
            |> array_values(...)
            |> array_map(static fn(TaskCommentDecisionEntity $decision): ?int => $decision->getDecidedById(), ?)
            |> array_filter(...)
            |> array_values(...);
    }

    /**
     * @param array<int, UserEntity> $users
     * @param array<int, TaskCommentDecisionEntity> $decisions
     * @param array<int, list<TaskCommentDecisionOptionEntity>> $options
     * @return array<string, mixed>
     */
    private function projectComment(
        TaskCommentEntity $comment,
        int $actorId,
        array $users,
        array $decisions,
        array $options,
    ): array {
        $decision = $decisions[$comment->getId()] ?? null;
        $decisionId = $decision?->getId();
        return $this->buildComment(
            $comment,
            $actorId,
            $users[$comment->getAuthorId()] ?? null,
            $decision,
            $decisionId === null ? [] : ($options[$decisionId] ?? []),
            $users,
        );
    }

    /**
     * @param list<TaskCommentDecisionOptionEntity> $options
     * @param array<int, UserEntity> $users
     * @return array<string, mixed>
     */
    private function buildComment(
        TaskCommentEntity  $comment,
        int                $actorId,
        ?UserEntity        $author,
        ?TaskCommentDecisionEntity $decision,
        array              $options,
        array              $users,
    ): array
    {
        $authorId = $comment->getAuthorId();
        $isAuthor = $authorId === $actorId;
        $created = $comment->getCreated()->format(DateTimeFormat::SQL);
        $updated = $comment->getUpdated()->format(DateTimeFormat::SQL);

        return [
            'id' => $comment->getId(),
            'taskId' => $comment->getTaskId(),
            'authorId' => $authorId,
            'authorDisplayName' => $author?->getDisplayName() ?? 'Unknown',
            'body' => $comment->getBody(),
            'created' => $created,
            'updated' => $updated,
            // Compare the persisted/API representation so a fresh edit response
            // matches a reload. In-memory DateTime values keep full precision.
            'edited' => strcmp($updated, $created) > 0,
            'canEdit' => $isAuthor,
            'canDelete' => $isAuthor,
            'decision' => $decision === null
                ? null
                : $this->buildDecision($decision, $options, $users),
        ];
    }

    /**
     * @param list<TaskCommentDecisionOptionEntity> $options
     * @param array<int, UserEntity> $users
     * @return array<string, mixed>
     */
    private function buildDecision(TaskCommentDecisionEntity $decision, array $options, array $users): array
    {
        $chosenOptionId = $decision->getChosenOptionId();
        $decided = $chosenOptionId !== null;
        $decidedById = $decision->getDecidedById();
        $decidedBy = $decidedById === null ? null : ($users[$decidedById] ?? null);

        return [
            'type' => $decision->getType()->value,
            'status' => $decided ? 'decided' : 'undecided',
            'canDecide' => !$decided,
            'options' => array_map(
                static fn(TaskCommentDecisionOptionEntity $option): array => [
                    'id' => $option->getId(),
                    'label' => $option->getLabel(),
                    'text' => $option->getText(),
                    'position' => $option->getPosition(),
                ],
                $options,
            ),
            'chosenOptionId' => $chosenOptionId,
            'decidedById' => $decidedById,
            'decidedByDisplayName' => $decided ? ($decidedBy?->getDisplayName() ?? 'Unknown') : null,
            'decidedAt' => $decision->getDecidedAt()?->format(DateTimeFormat::SQL),
        ];
    }

    private function normalizeBody(string $body): string
    {
        if (!mb_check_encoding($body, 'UTF-8')) {
            throw new ProjectTaskValidationException('Comment body must be valid UTF-8.');
        }
        $body = mb_trim($body);
        if ($body === '' || mb_strlen($body) > self::MAX_BODY_LENGTH) {
            throw new ProjectTaskValidationException(
                'Comment body must be between 1 and ' . self::MAX_BODY_LENGTH . ' characters.'
            );
        }
        return $body;
    }
}

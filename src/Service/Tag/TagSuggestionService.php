<?php

declare(strict_types=1);

namespace SmolCms\Service\Tag;

use DateTime;
use PDO;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Persistence\TagApprovalEntity;
use SmolCms\Data\Persistence\TagSuggestionEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\QueryCriteria;
use SmolCms\Service\DB\SqlHelper;
use SmolCms\Service\DB\TagApprovalService;
use SmolCms\Service\DB\UserService;

readonly class TagSuggestionService extends EntityService
{
    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private ImageEntityService $imageEntityService,
        private TagService $tagService,
        private TagAssociationService $tagAssociationService,
        private TagApprovalService $tagApprovalService,
        private UserService $userService,
        private AuditLogService $auditLogService,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /**
     * Stores normalized suggestions, excluding real tags and suggestions already queued for this image.
     * Every name must be well-formed; request validation guarantees this.
     *
     * @param list<string> $tagNames
     * @return list<string>
     */
    public function createSuggestions(int $imageId, int $userId, array $tagNames): array
    {
        return $this->withinTransaction(function () use ($imageId, $userId, $tagNames): array {
            // Verify both foreign-key parents inside the write transaction. The
            // controller also checks access, but a concurrent deletion must not
            // turn an FK failure into "already suggested" handling below.
            if ($this->imageEntityService->findOneById($imageId) === null) {
                throw new PersistenceException("Cannot suggest tags for missing image: $imageId");
            }
            if ($this->userService->findOneById($userId) === null) {
                throw new PersistenceException("Cannot suggest tags for missing user: $userId");
            }

            $storedNames = [];
            $seenNames = [];

            foreach ($tagNames as $tagName) {
                $normalizedName = TagName::normalizeWritableTag($tagName);
                if (isset($seenNames[$normalizedName])) {
                    continue;
                }
                $seenNames[$normalizedName] = true;

                if ($this->tagService->getUsageCount($normalizedName) !== null
                    || $this->findSuggestion($imageId, $normalizedName) !== null) {
                    continue;
                }

                $suggestion = new TagSuggestionEntity(
                    id: null,
                    imageId: $imageId,
                    tagName: $normalizedName,
                    userId: $userId,
                    created: new DateTime(),
                );
                try {
                    $this->saveAsNew($suggestion);
                } catch (PersistenceException $exception) {
                    if (SqlHelper::isUniqueConstraintViolation($exception)) {
                        continue;
                    }
                    throw $exception;
                }
                $storedNames[] = $normalizedName;
            }

            return $storedNames;
        });
    }

    /**
     * Oldest-first moderation queue.
     *
     * @return list<array{id: int, tagName: string, imageId: int, imageExists: bool, suggestedBy: array{id: int, displayName: string}, created: string}>
     */
    public function getQueue(): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(TagSuggestionEntity::class)
            ->orderByColumn('created')
            ->orderByColumn('id');
        $suggestions = $this->execute($criteria) ?? [];

        $userIds = [];
        $imageIds = [];
        foreach ($suggestions as $suggestion) {
            $userIds[$suggestion->getUserId()] = $suggestion->getUserId();
            $imageIds[$suggestion->getImageId()] = $suggestion->getImageId();
        }
        $users = $this->userService->findByIds(array_values($userIds));
        $images = $this->imageEntityService->findByIds(array_values($imageIds));

        $queue = [];
        foreach ($suggestions as $suggestion) {
            $user = $users[$suggestion->getUserId()] ?? null;
            $queue[] = [
                'id' => (int)$suggestion->getId(),
                'tagName' => $suggestion->getTagName(),
                'imageId' => $suggestion->getImageId(),
                'imageExists' => isset($images[$suggestion->getImageId()]),
                'suggestedBy' => [
                    'id' => $suggestion->getUserId(),
                    'displayName' => $user?->getDisplayName() ?? '',
                ],
                'created' => $suggestion->getCreated()->format(DateTimeFormat::SQL),
            ];
        }
        return $queue;
    }

    /** Approves a suggestion atomically; false means the suggestion cannot be approved. */
    public function approve(int $suggestionId, ?int $actorId = null): bool
    {
        return $this->withinTransaction(function () use ($suggestionId, $actorId): bool {
            $suggestion = $this->findSuggestionById($suggestionId);
            if ($suggestion === null
                || TagName::isReserved($suggestion->getTagName())
                || $this->imageEntityService->findOneById($suggestion->getImageId()) === null
            ) {
                return false;
            }

            $tagId = $this->tagService->findOrCreateTagId($suggestion->getTagName(), 'General');
            $this->tagAssociationService->attachTagToImage($suggestion->getImageId(), $suggestion->getTagName());
            $this->tagApprovalService->saveAsNew(new TagApprovalEntity(
                id: null,
                tagId: $tagId,
                userId: $suggestion->getUserId(),
                created: new DateTime(),
            ));
            $this->auditLogService->record(
                $actorId,
                AuditActionType::TAG_SUGGESTION_APPROVED,
                $this->auditContext($suggestion),
            );
            $this->deleteSuggestion($suggestionId);
            return true;
        });
    }

    /** Rejects a suggestion; false means the suggestion id is unknown. */
    public function reject(int $suggestionId, ?int $actorId = null): bool
    {
        return $this->withinTransaction(function () use ($suggestionId, $actorId): bool {
            $suggestion = $this->findSuggestionById($suggestionId);
            if ($suggestion === null) {
                return false;
            }
            $this->auditLogService->record(
                $actorId,
                AuditActionType::TAG_SUGGESTION_REJECTED,
                $this->auditContext($suggestion),
            );
            $this->deleteSuggestion($suggestionId);
            return true;
        });
    }

    private function auditContext(TagSuggestionEntity $suggestion): string
    {
        return sprintf(
            'suggestion_id=%d;image_id=%d;tag=%s',
            (int)$suggestion->getId(),
            $suggestion->getImageId(),
            $suggestion->getTagName(),
        );
    }

    private function findSuggestion(int $imageId, string $tagName): ?TagSuggestionEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(TagSuggestionEntity::class)
            ->andWhereColumn('image_id', QueryCriteria::OPERATOR_EQUALS, 'image_id')
            ->andWhereRaw('tag_name = :tag_name COLLATE NOCASE')
            ->withParameters(['image_id' => $imageId, 'tag_name' => $tagName])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    private function findSuggestionById(int $suggestionId): ?TagSuggestionEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(TagSuggestionEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $suggestionId])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    private function deleteSuggestion(int $suggestionId): void
    {
        $criteria = new QueryCriteria();
        $criteria->delete(TagSuggestionEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $suggestionId]);
        $this->execute($criteria);
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\Tag;

use PDO;
use RuntimeException;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Persistence\ImageTagEntity;
use SmolCms\Data\Persistence\TagEntity;
use SmolCms\Exception\ImageTagMutationForbiddenException;
use SmolCms\Exception\PersistenceException;
use SmolCms\Exception\TagmeRemovalBlockedException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\QueryCriteria;
use SmolCms\Service\DB\SqlHelper;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Image\ImageTagMutationPolicy;

/**
 * Image/tag associations, the maintained global and per-user usage counters,
 * tagme removal rules, and their audit entries.
 */
readonly class TagAssociationService extends EntityService
{
    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private AuditLogService $auditLogService,
        private TagService $tagService,
        private UserTagUsageService $userTagUsageService,
        private UserService $userService,
        private ImageTagMutationPolicy $tagMutationPolicy,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /**
     * Attaches a tag to an existing image. Repeated attachment is a no-op and never
     * increments usage_count more than once for the image/tag pair.
     */
    public function attachTagToImage(int $imageId, string $tagName, ?int $actorId = null): bool
    {
        if ($imageId < 1) {
            return false;
        }
        $normalizedName = TagName::normalizeWritableTag($tagName);

        return $this->withinTransaction(function () use ($imageId, $normalizedName, $actorId): bool {
            $image = $this->findImage($imageId);
            if ($image === null) {
                return false;
            }
            $this->assertTagMutationAllowed($image, $actorId);
            return $this->attachTagToImageWithinTransaction($imageId, $normalizedName);
        });
    }

    /** Attaches an already authorized association inside the current transaction. */
    private function attachTagToImageWithinTransaction(int $imageId, string $normalizedName): bool
    {
        $tagId = $this->tagService->findOrCreateTagId($normalizedName);
        try {
            $this->saveAsNew(new ImageTagEntity($imageId, $tagId));
        } catch (PersistenceException $exception) {
            if (SqlHelper::isUniqueConstraintViolation($exception)) {
                return false;
            }
            throw $exception;
        }

        $tag = $this->tagService->findTagByName($normalizedName);
        if ($tag === null) {
            throw new RuntimeException('Could not find the tag that was just attached.');
        }
        $tag->setUsageCount($tag->getUsageCount() + 1);
        $this->update($tag);
        return true;
    }

    /**
     * Removes one image/tag association and decrements usage_count only when it existed.
     */
    public function detachTagFromImage(int $imageId, string $tagName, ?int $actorId = null): bool
    {
        if ($imageId < 1) {
            return false;
        }
        $normalizedName = TagName::normalizeTag($tagName);

        return $this->withinTransaction(function () use ($imageId, $normalizedName, $actorId): bool {
            $image = $this->findImage($imageId);
            if ($image === null) {
                return false;
            }
            $this->assertTagMutationAllowed($image, $actorId);
            return $this->detachTagFromImageWithinTransaction($imageId, $normalizedName);
        });
    }

    /** Detaches an already authorized association inside the current transaction. */
    private function detachTagFromImageWithinTransaction(int $imageId, string $normalizedName): bool
    {
        $tag = $this->tagService->findTagByName($normalizedName);
        if ($tag === null) {
            return false;
        }

        $associationCriteria = new QueryCriteria();
        $associationCriteria->delete(ImageTagEntity::class)
            ->andWhereColumn('image_id', QueryCriteria::OPERATOR_EQUALS, 'image_id')
            ->andWhereColumn('tag_id', QueryCriteria::OPERATOR_EQUALS, 'tag_id')
            ->withParameters(['image_id' => $imageId, 'tag_id' => $tag->getId()]);
        $statement = $this->prepare($associationCriteria);
        $statement->execute();
        if ($statement->rowCount() === 0) {
            return false;
        }

        $this->decrementUsageCount($tag);
        return true;
    }

    /**
     * Applies existing tags and also identifies associations newly created by this call.
     * Every name must be well-formed; request validation guarantees this.
     *
     * @param list<string> $tagNames
     * @return array{applied: list<string>, unknown: list<string>, newlyAttached: list<string>}
     */
    public function addTagsToImageWithChanges(int $imageId, array $tagNames, ?int $actorId = null): array
    {
        return $this->runInTransaction(function () use ($imageId, $tagNames, $actorId): array {
            $applied = [];
            $unknown = [];
            $newlyAttached = [];
            $seen = [];

            $image = $imageId < 1 ? null : $this->findImage($imageId);
            if ($image === null) {
                return [
                    'applied' => $applied,
                    'unknown' => $unknown,
                    'newlyAttached' => $newlyAttached,
                ];
            }
            $this->assertTagMutationAllowed($image, $actorId);

            foreach ($tagNames as $tagName) {
                $normalizedName = TagName::normalizeWritableTag($tagName);
                if (isset($seen[$normalizedName])) {
                    continue;
                }
                $seen[$normalizedName] = true;

                if ($this->tagService->findTagByName($normalizedName) === null) {
                    $unknown[] = $normalizedName;
                    continue;
                }

                $applied[] = $normalizedName;
                if ($this->attachTagToImageWithinTransaction($imageId, $normalizedName)) {
                    $newlyAttached[] = $normalizedName;
                    $this->recordImageTagAudit($actorId, AuditActionType::TAG_ADDED, $imageId, $normalizedName);
                    if ($actorId !== null) {
                        $this->userTagUsageService->recordTagAdded($actorId, $normalizedName);
                    }
                }
            }

            return [
                'applied' => $applied,
                'unknown' => $unknown,
                'newlyAttached' => $newlyAttached,
            ];
        });
    }

    /**
     * Removes a tag from an image, except that tagme requires ten other image tags.
     *
     * @throws TagmeRemovalBlockedException When the tagme minimum-tag rule is not met.
     */
    public function removeTagFromImage(int $imageId, string $tagName, ?int $actorId = null): bool
    {
        if ($imageId < 1) {
            return false;
        }
        $normalizedName = TagName::normalizeTag($tagName);

        return $this->runInTransaction(function () use ($imageId, $normalizedName, $actorId): bool {
            $image = $this->findImage($imageId);
            if ($image === null) {
                return false;
            }
            $this->assertTagMutationAllowed($image, $actorId);

            $tag = $this->tagService->findTagByName($normalizedName);
            if ($tag === null) {
                return false;
            }

            $attachedTags = $this->getTagsAttachedToImage($imageId);
            $isAttached = false;
            foreach ($attachedTags as $attachedTag) {
                if ($attachedTag->getId() === $tag->getId()) {
                    $isAttached = true;
                    break;
                }
            }
            if (!$isAttached) {
                return false;
            }

            if ($normalizedName === 'tagme' && count($attachedTags) < 11) {
                throw new TagmeRemovalBlockedException(
                    'The tagme tag can only be removed from images with ten other tags.'
                );
            }

            $removed = $this->detachTagFromImageWithinTransaction($imageId, $normalizedName);
            if ($removed) {
                $this->recordImageTagAudit($actorId, AuditActionType::TAG_REMOVED, $imageId, $normalizedName);
                if ($actorId !== null) {
                    $this->userTagUsageService->recordTagRemoved($actorId, $normalizedName);
                }
            }
            return $removed;
        });
    }

    public function countTagsForImage(int $imageId): int
    {
        $criteria = new QueryCriteria();
        $criteria->select(ImageTagEntity::class)
            ->andWhereColumn('image_id', QueryCriteria::OPERATOR_EQUALS, 'image_id')
            ->withParameters(['image_id' => $imageId]);
        return $this->countResults($criteria);
    }

    /**
     * Removes all associations for an image and returns the number removed.
     */
    public function detachAllFromImage(int $imageId): int
    {
        return $this->withinTransaction(function () use ($imageId): int {
            $this->decrementUsageCounts($this->getTagsAttachedToImage($imageId));

            $associationCriteria = new QueryCriteria();
            $associationCriteria->delete(ImageTagEntity::class)
                ->andWhereColumn('image_id', QueryCriteria::OPERATOR_EQUALS, 'image_id')
                ->withParameters(['image_id' => $imageId]);
            $statement = $this->prepare($associationCriteria);
            $statement->execute();
            return $statement->rowCount();
        });
    }

    /**
     * @return list<string>
     */
    public function getTagsForImage(int $imageId): array
    {
        $tags = $this->getTagsAttachedToImage($imageId);
        return array_map(static fn(TagEntity $tag): string => $tag->getName(), $tags);
    }

    /**
     * @param list<int> $tagIds
     * @return array<TagEntity>
     */
    private function findTagsByIds(array $tagIds): array
    {
        if ($tagIds === []) {
            return [];
        }
        [$placeholders, $parameters] = $this->buildInClause('tag_id', $tagIds);
        $criteria = new QueryCriteria();
        $criteria->select(TagEntity::class)
            ->andWhereRaw('id IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters)
            ->orderByRaw('name COLLATE NOCASE')
            ->orderByColumn('name');
        return $this->execute($criteria) ?? [];
    }

    /** @return array<TagEntity> tags attached to the image, ordered by name */
    private function getTagsAttachedToImage(int $imageId): array
    {
        $associationCriteria = new QueryCriteria();
        $associationCriteria->select(ImageTagEntity::class)
            ->andWhereColumn('image_id', QueryCriteria::OPERATOR_EQUALS, 'image_id')
            ->withParameters(['image_id' => $imageId]);
        $associations = $this->execute($associationCriteria) ?? [];
        if ($associations === []) {
            return [];
        }

        $tagIds = [];
        foreach ($associations as $association) {
            $tagId = $association->getTagId();
            $tagIds[$tagId] = $tagId;
        }
        return $this->findTagsByIds(array_values($tagIds));
    }

    private function findImage(int $imageId): ?ImageEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ImageEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'image_id')
            ->withParameters(['image_id' => $imageId])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    /**
     * Rechecks the current row and actor while the write transaction is open.
     * A null actor denotes an internal/system association write, not a user request.
     *
     * @throws ImageTagMutationForbiddenException When the fresh policy denies the actor.
     */
    private function assertTagMutationAllowed(ImageEntity $image, ?int $actorId): void
    {
        if ($actorId === null) {
            return;
        }
        $imageId = $image->getId();
        $actor = $this->userService->findOneById($actorId);
        if ($imageId === null || $actor === null) {
            throw new ImageTagMutationForbiddenException();
        }

        $allowed = $this->tagMutationPolicy->canMutateTags(
            $image,
            $actor->getAccessLevel(),
            $actorId,
            fn(): bool => in_array('tagme', $this->getTagsForImage($imageId), true),
        );
        if (!$allowed) {
            throw new ImageTagMutationForbiddenException();
        }
    }

    /** Decrements the usage counter, never letting it drop below zero. */
    private function decrementUsageCount(TagEntity $tag): void
    {
        if ($tag->getUsageCount() < 1) {
            return;
        }
        $tag->setUsageCount($tag->getUsageCount() - 1);
        $this->update($tag);
    }

    /**
     * Bulk-decrements the usage counters through the entity save mechanism within
     * one transaction.
     *
     * @param array<TagEntity> $tags
     */
    private function decrementUsageCounts(array $tags): void
    {
        foreach ($tags as $tag) {
            if ($tag->getUsageCount() > 0) {
                $tag->setUsageCount($tag->getUsageCount() - 1);
            }
        }
        $this->saveAll($tags);
    }

    private function recordImageTagAudit(
        ?int $actorId,
        AuditActionType $actionType,
        int $imageId,
        string $tagName,
    ): void
    {
        $this->auditLogService->record($actorId, $actionType, "image_id=$imageId;tag=$tagName");
    }

    /**
     * @param list<int> $values
     * @return array{0: list<string>, 1: array<string, int>}
     */
    private static function buildInClause(string $parameterPrefix, array $values): array
    {
        $placeholders = [];
        $parameters = [];
        foreach (array_values($values) as $index => $value) {
            $parameterName = "{$parameterPrefix}_$index";
            $placeholders[] = ":$parameterName";
            $parameters[$parameterName] = $value;
        }
        return [$placeholders, $parameters];
    }
}

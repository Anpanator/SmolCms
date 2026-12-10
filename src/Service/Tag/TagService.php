<?php

declare(strict_types=1);

namespace SmolCms\Service\Tag;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Persistence\ImageTagEntity;
use SmolCms\Data\Persistence\TagCategoryEntity;
use SmolCms\Data\Persistence\TagEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Exception\TagmeRemovalBlockedException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\QueryCriteria;
use Throwable;

/**
 * Tag and tag-category persistence, including the maintained image usage counter.
 * Auditable changes record their audit entry inside the same transaction; the
 * actor id is supplied by the caller.
 */
readonly class TagService extends EntityService
{
    private const string DEFAULT_CATEGORY = 'General';
    public const int BROWSE_PER_PAGE = 25;
    private const int SUGGEST_LIMIT = 15;

    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private AuditLogService $auditLogService,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /** Normalizes and validates a tag name using Unicode lowercase folding. */
    public static function normalizeName(string $name): string
    {
        $normalized = TagName::normalize($name);
        TagName::assertValid($normalized);
        return $normalized;
    }

    /** Applies Unicode full case folding and normalizes whitespace, without validation. */
    public static function normalizeTagName(string $name): string
    {
        return TagName::normalize($name);
    }

    /**
     * Whether a tag category with this name exists (case-insensitive, like tag creation).
     */
    public function categoryExists(string $name): bool
    {
        return $this->findCategory(self::normalizeCategoryName($name)) !== null;
    }

    /**
     * @return array{name: string, category: string, usageCount: int}|null Null means duplicate name.
     */
    public function createTag(string $name, ?string $categoryName = null): ?array
    {
        $normalizedName = self::normalizeName($name);
        $normalizedCategory = self::normalizeCategoryName($categoryName ?? self::DEFAULT_CATEGORY);

        return $this->withinTransaction(function () use ($normalizedName, $normalizedCategory): ?array {
            $category = $this->findCategory($normalizedCategory);
            if ($category === null) {
                throw new InvalidArgumentException("Unknown tag category: $normalizedCategory");
            }
            if ($this->findTag($normalizedName) !== null) {
                return null;
            }

            try {
                $this->saveAsNew(new TagEntity(null, $normalizedName, $category->getId()));
            } catch (PersistenceException $exception) {
                if (self::isUniqueConstraintViolation($exception)) {
                    return null;
                }
                throw $exception;
            }

            return [
                'name' => $normalizedName,
                'category' => $category->getName(),
                'usageCount' => 0,
            ];
        });
    }

    /**
     * @return string|null Null means duplicate name.
     */
    public function createCategory(string $name): ?string
    {
        $normalizedName = self::normalizeCategoryName($name);

        return $this->withinTransaction(function () use ($normalizedName): ?string {
            if ($this->findCategory($normalizedName) !== null) {
                return null;
            }

            try {
                $this->saveAsNew(new TagCategoryEntity(null, $normalizedName));
            } catch (PersistenceException $exception) {
                if (self::isUniqueConstraintViolation($exception)) {
                    return null;
                }
                throw $exception;
            }

            return $normalizedName;
        });
    }

    /**
     * Ensures a tag exists and returns its ID. This is used by uploads and supports tags
     * created outside the moderation API as well.
     */
    public function findOrCreateTagId(string $name, ?string $categoryName = null): int
    {
        $normalizedName = self::normalizeName($name);
        $normalizedCategory = self::normalizeCategoryName($categoryName ?? self::DEFAULT_CATEGORY);

        return $this->withinTransaction(function () use ($normalizedName, $normalizedCategory): int {
            $tag = $this->findTag($normalizedName);
            if ($tag !== null) {
                return $tag->getId();
            }

            $category = $this->findCategory($normalizedCategory);
            if ($category === null) {
                throw new InvalidArgumentException("Unknown tag category: $normalizedCategory");
            }

            try {
                $this->saveAsNew(new TagEntity(null, $normalizedName, $category->getId()));
            } catch (PersistenceException $exception) {
                if (!self::isUniqueConstraintViolation($exception)) {
                    throw $exception;
                }
            }

            $tag = $this->findTag($normalizedName);
            if ($tag === null) {
                throw new RuntimeException('Could not find or create the requested tag.');
            }
            return $tag->getId();
        });
    }

    /**
     * Attaches a tag to an existing image. Repeated attachment is a no-op and never
     * increments usage_count more than once for the image/tag pair.
     */
    public function attachTagToImage(int $imageId, string $tagName): bool
    {
        if ($imageId < 1) {
            return false;
        }
        $normalizedName = self::normalizeName($tagName);

        return $this->withinTransaction(function () use ($imageId, $normalizedName): bool {
            if (!$this->imageExists($imageId)) {
                return false;
            }

            $tagId = $this->findOrCreateTagId($normalizedName);
            try {
                $this->saveAsNew(new ImageTagEntity($imageId, $tagId));
            } catch (PersistenceException $exception) {
                if (self::isUniqueConstraintViolation($exception)) {
                    return false;
                }
                throw $exception;
            }

            $tag = $this->findTagById($tagId);
            if ($tag === null) {
                throw new RuntimeException('Could not find the tag that was just attached.');
            }
            $tag->setUsageCount($tag->getUsageCount() + 1);
            $this->update($tag);
            return true;
        });
    }

    /**
     * Removes one image/tag association and decrements usage_count only when it existed.
     */
    public function detachTagFromImage(int $imageId, string $tagName): bool
    {
        if ($imageId < 1) {
            return false;
        }
        $normalizedName = self::normalizeName($tagName);

        return $this->withinTransaction(function () use ($imageId, $normalizedName): bool {
            $tag = $this->findTag($normalizedName);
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
        });
    }

    /**
     * Applies existing tags to an image without creating unknown tags.
     *
     * @param list<string> $tagNames
     * @return array{applied: list<string>, unknown: list<string>}
     */
    public function addTagsToImage(int $imageId, array $tagNames, ?int $actorId = null): array
    {
        $result = $this->addTagsToImageWithChanges($imageId, $tagNames, $actorId);
        return [
            'applied' => $result['applied'],
            'unknown' => $result['unknown'],
        ];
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
        return $this->withinTransaction(function () use ($imageId, $tagNames, $actorId): array {
            $applied = [];
            $unknown = [];
            $newlyAttached = [];
            $seen = [];

            if ($imageId < 1 || !$this->imageExists($imageId)) {
                return [
                    'applied' => $applied,
                    'unknown' => $unknown,
                    'newlyAttached' => $newlyAttached,
                ];
            }

            foreach ($tagNames as $tagName) {
                $normalizedName = self::normalizeName($tagName);
                if (isset($seen[$normalizedName])) {
                    continue;
                }
                $seen[$normalizedName] = true;

                if ($this->findTag($normalizedName) === null) {
                    $unknown[] = $normalizedName;
                    continue;
                }

                $applied[] = $normalizedName;
                if ($this->attachTagToImage($imageId, $normalizedName)) {
                    $newlyAttached[] = $normalizedName;
                    $this->recordImageTagAudit($actorId, AuditActionType::TAG_ADDED, $imageId, $normalizedName);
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
        $normalizedName = self::normalizeName($tagName);

        return $this->withinTransaction(function () use ($imageId, $normalizedName, $actorId): bool {
            $tag = $this->findTag($normalizedName);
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

            $removed = $this->detachTagFromImage($imageId, $normalizedName);
            if ($removed) {
                $this->recordImageTagAudit($actorId, AuditActionType::TAG_REMOVED, $imageId, $normalizedName);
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
     * Deleting tagme is prohibited whether addressed by name or ID.
     */
    public function deleteTag(string $name, ?int $actorId = null): bool
    {
        $normalizedName = self::normalizeName($name);
        return $this->withinTransaction(function () use ($normalizedName, $actorId): bool {
            $tag = $this->findTag($normalizedName);
            if ($tag === null || !$this->deleteTagEntityWithinTransaction($tag)) {
                return false;
            }
            $this->recordTagDeletedAudit($actorId, $normalizedName);
            return true;
        });
    }

    public function deleteTagByName(string $name, ?int $actorId = null): bool
    {
        return $this->deleteTag($name, $actorId);
    }

    public function deleteTagById(int $tagId, ?int $actorId = null): bool
    {
        return $this->withinTransaction(function () use ($tagId, $actorId): bool {
            $tag = $tagId > 0 ? $this->findTagById($tagId) : null;
            if ($tag === null || !$this->deleteTagEntityWithinTransaction($tag)) {
                return false;
            }
            $this->recordTagDeletedAudit($actorId, $tag->getName());
            return true;
        });
    }

    /**
     * @return list<string>
     */
    public function getCategoryNames(): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(TagCategoryEntity::class)
            ->orderByRaw('name COLLATE NOCASE')
            ->orderByColumn('name');
        $categories = $this->execute($criteria) ?? [];
        return array_map(
            static fn(TagCategoryEntity $category): string => $category->getName(),
            $categories
        );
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
     * Public, case-insensitive prefix suggestions ordered by usage and name.
     *
     * @return list<string>
     */
    public function suggestTags(string $prefix): array
    {
        $normalizedPrefix = self::normalizeTagName($prefix);
        if ($normalizedPrefix === '') {
            return [];
        }

        $criteria = new QueryCriteria();
        $criteria->select(TagEntity::class)
            ->andWhereRaw("name COLLATE NOCASE LIKE :prefix ESCAPE '\\'")
            ->withParameters(['prefix' => self::escapeLikePattern($normalizedPrefix) . '%'])
            ->orderByColumn('usage_count', QueryCriteria::ORDER_DESC)
            ->orderByRaw('name COLLATE NOCASE')
            ->maxResults(self::SUGGEST_LIMIT);
        $tags = $this->execute($criteria) ?? [];
        return array_map(static fn(TagEntity $tag): string => $tag->getName(), $tags);
    }

    /**
     * Moderation browse results, including a filtered total and page metadata.
     *
     * @return array{tags: list<array{name: string, category: string, usageCount: int}>, page: int, perPage: int, total: int}
     */
    public function browseTags(int $page = 1, string $query = ''): array
    {
        if ($page < 1 || $page > intdiv(PHP_INT_MAX, self::BROWSE_PER_PAGE) + 1) {
            throw new InvalidArgumentException('Page must be a positive integer.');
        }

        $query = self::normalizeTagName($query);

        $countCriteria = new QueryCriteria();
        $countCriteria->select(TagEntity::class);
        self::applyBrowseFilter($countCriteria, $query);
        $total = $this->countResults($countCriteria);

        $pageCriteria = new QueryCriteria();
        $pageCriteria->select(TagEntity::class)
            ->orderByColumn('usage_count', QueryCriteria::ORDER_DESC)
            ->orderByRaw('name COLLATE NOCASE')
            ->maxResults(self::BROWSE_PER_PAGE)
            ->skipResults(($page - 1) * self::BROWSE_PER_PAGE);
        self::applyBrowseFilter($pageCriteria, $query);
        $tags = $this->execute($pageCriteria) ?? [];

        return [
            'tags' => $this->withCategoryNames($tags),
            'page' => $page,
            'perPage' => self::BROWSE_PER_PAGE,
            'total' => $total,
        ];
    }

    /**
     * Most-used tags with their category names, excluding an optional tag name.
     *
     * @return list<array{name: string, category: string}>
     */
    public function getMostUsedTags(int $limit, ?string $excludedName = null): array
    {
        if ($limit < 1) {
            return [];
        }

        $criteria = new QueryCriteria();
        $criteria->select(TagEntity::class)
            ->orderByColumn('usage_count', QueryCriteria::ORDER_DESC)
            ->orderByRaw('name COLLATE NOCASE')
            ->orderByColumn('name')
            ->maxResults($limit);
        if ($excludedName !== null) {
            $criteria->andWhereRaw('name <> :excluded_name COLLATE NOCASE')
                ->withParameters(['excluded_name' => $excludedName]);
        }

        $result = [];
        foreach ($this->withCategoryNames($this->execute($criteria) ?? []) as $tag) {
            $result[] = ['name' => $tag['name'], 'category' => $tag['category']];
        }
        return $result;
    }

    /**
     * @param list<int> $tagIds
     * @return array<int, array{name: string, category: string}>
     */
    public function getTagSummariesByIds(array $tagIds): array
    {
        $tags = [];
        foreach (array_chunk(array_values(array_unique($tagIds)), 500) as $chunk) {
            array_push($tags, ...$this->findTagsByIds($chunk));
        }
        if ($tags === []) {
            return [];
        }

        $categoryIds = [];
        foreach ($tags as $tag) {
            $categoryIds[$tag->getCategoryId()] = $tag->getCategoryId();
        }
        $categoryNames = [];
        foreach ($this->findCategoriesByIds(array_values($categoryIds)) as $category) {
            $categoryId = $category->getId();
            if ($categoryId !== null) {
                $categoryNames[$categoryId] = $category->getName();
            }
        }

        $result = [];
        foreach ($tags as $tag) {
            $tagId = $tag->getId();
            $categoryName = $categoryNames[$tag->getCategoryId()] ?? null;
            if ($tagId === null || $categoryName === null) {
                continue;
            }
            $result[$tagId] = ['name' => $tag->getName(), 'category' => $categoryName];
        }
        return $result;
    }

    /**
     * Counts tags only across the images on the current image-list page.
     *
     * @param list<int> $imageIds
     * @return list<array{name: string, imageCount: int}>
     */
    public function getTopTagsForImages(array $imageIds, int $limit = 25): array
    {
        $uniqueIds = [];
        foreach ($imageIds as $imageId) {
            if (is_int($imageId) && $imageId > 0) {
                $uniqueIds[$imageId] = $imageId;
            }
        }
        if ($uniqueIds === [] || $limit < 1) {
            return [];
        }

        // image_tag rows are unique per image/tag pair, so per-tag row counts
        // equal the distinct image counts
        $usageCounts = [];
        foreach ($this->findAssociationsByImageIds(array_values($uniqueIds)) as $association) {
            $tagId = $association->getTagId();
            $usageCounts[$tagId] = ($usageCounts[$tagId] ?? 0) + 1;
        }
        if ($usageCounts === []) {
            return [];
        }

        $tags = $this->findTagsByIds(array_keys($usageCounts));
        usort($tags, static function (TagEntity $a, TagEntity $b) use ($usageCounts): int {
            $countDifference = $usageCounts[$b->getId()] <=> $usageCounts[$a->getId()];
            if ($countDifference !== 0) {
                return $countDifference;
            }
            // strcasecmp mirrors the case-insensitive (ASCII) NOCASE collation,
            // strcmp breaks remaining ties exactly like the second ORDER BY term
            return strcasecmp($a->getName(), $b->getName()) ?: strcmp($a->getName(), $b->getName());
        });

        $result = [];
        foreach (array_slice($tags, 0, $limit) as $tag) {
            $result[] = [
                'name' => $tag->getName(),
                'imageCount' => $usageCounts[$tag->getId()],
            ];
        }
        return $result;
    }

    public function getUsageCount(string $tagName): ?int
    {
        $normalizedName = self::normalizeName($tagName);
        return $this->findTag($normalizedName)?->getUsageCount();
    }

    /** Finds the ID of an existing tag by name without creating it. */
    public function findTagIdByName(string $tagName): ?int
    {
        return $this->findTag(self::normalizeName($tagName))?->getId();
    }

    private function findTag(string $name): ?TagEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(TagEntity::class)
            ->andWhereRaw('name = :name COLLATE NOCASE')
            ->withParameters(['name' => $name])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    private function findTagById(int $tagId): ?TagEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(TagEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'tag_id')
            ->withParameters(['tag_id' => $tagId])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    private function findCategory(string $name): ?TagCategoryEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(TagCategoryEntity::class)
            ->andWhereRaw('name = :name COLLATE NOCASE')
            ->withParameters(['name' => $name])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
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

    /**
     * @param list<int> $categoryIds
     * @return array<TagCategoryEntity>
     */
    private function findCategoriesByIds(array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }
        [$placeholders, $parameters] = $this->buildInClause('category_id', $categoryIds);
        $criteria = new QueryCriteria();
        $criteria->select(TagCategoryEntity::class)
            ->andWhereRaw('id IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters)
            ->orderByRaw('name COLLATE NOCASE')
            ->orderByColumn('name');
        return $this->execute($criteria) ?? [];
    }

    /**
     * @param list<int> $imageIds
     * @return array<ImageTagEntity>
     */
    private function findAssociationsByImageIds(array $imageIds): array
    {
        [$placeholders, $parameters] = $this->buildInClause('image_id', $imageIds);
        $criteria = new QueryCriteria();
        $criteria->select(ImageTagEntity::class)
            ->andWhereRaw('image_id IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters);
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
            $tagIds[$association->getTagId()] = $association->getTagId();
        }
        return $this->findTagsByIds(array_values($tagIds));
    }

    private function imageExists(int $imageId): bool
    {
        $criteria = new QueryCriteria();
        $criteria->select(ImageEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'image_id')
            ->withParameters(['image_id' => $imageId])
            ->maxResults(1);
        return ($this->execute($criteria) ?? []) !== [];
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

    /**
     * @param array<TagEntity> $tags
     * @return list<array{name: string, category: string, usageCount: int}>
     */
    private function withCategoryNames(array $tags): array
    {
        if ($tags === []) {
            return [];
        }

        $categoryIds = [];
        foreach ($tags as $tag) {
            $categoryIds[$tag->getCategoryId()] = $tag->getCategoryId();
        }
        $categoryNames = [];
        foreach ($this->findCategoriesByIds(array_values($categoryIds)) as $category) {
            $categoryNames[$category->getId()] = $category->getName();
        }

        $result = [];
        foreach ($tags as $tag) {
            // missing categories behave like the INNER JOIN they replace: the row is dropped
            $categoryName = $categoryNames[$tag->getCategoryId()] ?? null;
            if ($categoryName === null) {
                continue;
            }
            $result[] = [
                'name' => $tag->getName(),
                'category' => $categoryName,
                'usageCount' => $tag->getUsageCount(),
            ];
        }
        return $result;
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

    private function recordTagDeletedAudit(?int $actorId, string $tagName): void
    {
        $this->auditLogService->record($actorId, AuditActionType::TAG_DELETED, "tag=$tagName");
    }

    private function deleteTagEntityWithinTransaction(TagEntity $tag): bool
    {
        if (mb_strtolower($tag->getName(), 'UTF-8') === 'tagme') {
            return false;
        }

        $associationCriteria = new QueryCriteria();
        $associationCriteria->delete(ImageTagEntity::class)
            ->andWhereColumn('tag_id', QueryCriteria::OPERATOR_EQUALS, 'tag_id')
            ->withParameters(['tag_id' => $tag->getId()]);
        $this->execute($associationCriteria);

        $tagCriteria = new QueryCriteria();
        $tagCriteria->delete(TagEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'tag_id')
            ->withParameters(['tag_id' => $tag->getId()]);
        $statement = $this->prepare($tagCriteria);
        $statement->execute();
        return $statement->rowCount() > 0;
    }

    private static function applyBrowseFilter(QueryCriteria $criteria, string $query): void
    {
        if ($query === '') {
            return;
        }
        $criteria->andWhereRaw("name COLLATE NOCASE LIKE :query ESCAPE '\\'")
            ->withParameters(['query' => '%' . self::escapeLikePattern($query) . '%']);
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

    private static function normalizeCategoryName(string $name): string
    {
        $normalized = TagName::normalizeCategory($name);
        TagName::assertValid($normalized);
        return $normalized;
    }

    private static function isUniqueConstraintViolation(Throwable $throwable): bool
    {
        for ($current = $throwable; $current !== null; $current = $current->getPrevious()) {
            $message = mb_strtolower($current->getMessage(), 'UTF-8');
            if (str_contains($message, 'unique constraint') || str_contains($message, 'duplicate entry')) {
                return true;
            }
        }
        return false;
    }

    public static function escapeLikePattern(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\Tag;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Persistence\ImageTagEntity;
use SmolCms\Data\Persistence\TagCategoryEntity;
use SmolCms\Data\Persistence\TagEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\QueryCriteria;
use SmolCms\Service\DB\SqlHelper;

/**
 * Tag and tag-category catalog persistence. Image associations and read models
 * live in TagAssociationService and TagQueryService respectively.
 */
readonly class TagService extends EntityService
{
    private const string DEFAULT_CATEGORY = 'General';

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

    /**
     * Whether a tag category with this name exists (case-insensitive, like tag creation).
     */
    public function categoryExists(string $name): bool
    {
        return $this->findCategory(TagName::normalizeCategoryName($name)) !== null;
    }

    /**
     * @return array{name: string, category: string, usageCount: int}|null Null means duplicate name.
     */
    public function createTag(string $name, ?string $categoryName = null): ?array
    {
        $normalizedName = TagName::normalizeWritableTag($name);
        $normalizedCategory = TagName::normalizeCategoryName($categoryName ?? self::DEFAULT_CATEGORY);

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
                if (SqlHelper::isUniqueConstraintViolation($exception)) {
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
        $normalizedName = TagName::normalizeCategoryName($name);

        return $this->withinTransaction(function () use ($normalizedName): ?string {
            if ($this->findCategory($normalizedName) !== null) {
                return null;
            }

            try {
                $this->saveAsNew(new TagCategoryEntity(null, $normalizedName));
            } catch (PersistenceException $exception) {
                if (SqlHelper::isUniqueConstraintViolation($exception)) {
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
        $normalizedName = TagName::normalizeWritableTag($name);
        $normalizedCategory = TagName::normalizeCategoryName($categoryName ?? self::DEFAULT_CATEGORY);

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
                if (!SqlHelper::isUniqueConstraintViolation($exception)) {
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
     * Deleting tagme is prohibited whether addressed by name or ID.
     */
    public function deleteTag(string $name, ?int $actorId = null): bool
    {
        $normalizedName = TagName::normalizeTag($name);
        return $this->withinTransaction(function () use ($normalizedName, $actorId): bool {
            $tag = $this->findTag($normalizedName);
            if ($tag === null || !$this->deleteTagEntityWithinTransaction($tag)) {
                return false;
            }
            $this->recordTagDeletedAudit($actorId, $normalizedName);
            return true;
        });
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

    public function getUsageCount(string $tagName): ?int
    {
        return $this->findTagByName($tagName)?->getUsageCount();
    }

    /** Finds an existing tag by its normalized name without creating it. */
    public function findTagByName(string $tagName): ?TagEntity
    {
        return $this->findTag(TagName::normalizeTag($tagName));
    }

    /** Finds the ID of an existing tag by name without creating it. */
    public function findTagIdByName(string $tagName): ?int
    {
        return $this->findTagByName($tagName)?->getId();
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
}

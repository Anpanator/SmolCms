<?php

declare(strict_types=1);

namespace SmolCms\Service\Tag;

use InvalidArgumentException;
use PDO;
use SmolCms\Data\Constant\MetaTag;
use SmolCms\Data\Persistence\ImageTagEntity;
use SmolCms\Data\Persistence\TagCategoryEntity;
use SmolCms\Data\Persistence\TagEntity;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\QueryCriteria;
use SmolCms\Service\DB\SqlHelper;

/**
 * Read models for tags: substring suggestions with meta-tag names, moderation
 * browse, most-used and quick-tag/cloud summaries. This service never writes.
 */
readonly class TagQueryService extends EntityService
{
    public const int BROWSE_PER_PAGE = 25;
    private const int SUGGEST_LIMIT = 15;

    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /**
     * Public, case-insensitive substring suggestions for regular tags, ordered by
     * usage and name, excluding reserved meta-tag names. A leading "-" is stripped.
     *
     * @return list<string>
     */
    public function suggestTagNames(string $query): array
    {
        return $this->findSuggestedTagNames(self::normalizeSuggestionQuery($query));
    }

    /**
     * Reserved meta-tag names matching the query anywhere, in alphabetical order.
     * A leading "-" is stripped before matching.
     *
     * @return list<string>
     */
    public function suggestMetaTagNames(string $query): array
    {
        return MetaTag::matchingNames(self::normalizeSuggestionQuery($query));
    }

    /**
     * @return array{tags: list<string>, metaTags: list<string>}
     */
    public function suggest(string $query): array
    {
        $normalizedQuery = self::normalizeSuggestionQuery($query);
        return [
            'tags' => $this->findSuggestedTagNames($normalizedQuery),
            'metaTags' => MetaTag::matchingNames($normalizedQuery),
        ];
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

        $query = TagName::normalize($query);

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
        $tags = $this->findTagsByIds($tagIds);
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

    /** @return list<string> */
    private function findSuggestedTagNames(string $normalizedQuery): array
    {
        if ($normalizedQuery === '') {
            return [];
        }

        $criteria = new QueryCriteria();
        $criteria->select(TagEntity::class);
        $reservedPlaceholders = $criteria->addInListParameters('reserved', MetaTag::names());
        $criteria->andWhereRaw("name COLLATE NOCASE LIKE :query ESCAPE '\\'")
            ->andWhereRaw('name COLLATE NOCASE NOT IN (' . $reservedPlaceholders . ')')
            ->withParameters(['query' => '%' . SqlHelper::escapeLikePattern($normalizedQuery) . '%'])
            ->orderByColumn('usage_count', QueryCriteria::ORDER_DESC)
            ->orderByRaw('name COLLATE NOCASE')
            ->orderByColumn('name')
            ->maxResults(self::SUGGEST_LIMIT);
        $tags = $this->execute($criteria) ?? [];
        return array_map(static fn(TagEntity $tag): string => $tag->getName(), $tags);
    }

    private static function normalizeSuggestionQuery(string $query): string
    {
        $normalized = TagName::normalize($query);
        if (str_starts_with($normalized, '-')) {
            $normalized = $normalized |> substr(?, 1) |> trim(...);
        }
        return $normalized;
    }

    /**
     * @param list<int> $tagIds
     * @return array<TagEntity>
     */
    private function findTagsByIds(array $tagIds): array
    {
        $tags = $this->findAllByColumnValues(
            TagEntity::class,
            'id',
            $tagIds,
            static function (QueryCriteria $criteria): void {
                $criteria->orderByRaw('name COLLATE NOCASE')
                    ->orderByColumn('name');
            },
        );
        usort($tags, static fn(TagEntity $a, TagEntity $b): int =>
            strcasecmp($a->getName(), $b->getName())
            ?: strcmp($a->getName(), $b->getName()));
        return $tags;
    }

    /**
     * @param list<int> $categoryIds
     * @return array<TagCategoryEntity>
     */
    private function findCategoriesByIds(array $categoryIds): array
    {
        $categories = $this->findAllByColumnValues(
            TagCategoryEntity::class,
            'id',
            $categoryIds,
            static function (QueryCriteria $criteria): void {
                $criteria->orderByRaw('name COLLATE NOCASE')
                    ->orderByColumn('name');
            },
        );
        usort($categories, static fn(TagCategoryEntity $a, TagCategoryEntity $b): int =>
            strcasecmp($a->getName(), $b->getName())
            ?: strcmp($a->getName(), $b->getName()));
        return $categories;
    }

    /**
     * @param list<int> $imageIds
     * @return array<ImageTagEntity>
     */
    private function findAssociationsByImageIds(array $imageIds): array
    {
        return $this->findAllByColumnValues(ImageTagEntity::class, 'image_id', $imageIds);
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

    private static function applyBrowseFilter(QueryCriteria $criteria, string $query): void
    {
        if ($query === '') {
            return;
        }
        $criteria->andWhereRaw("name COLLATE NOCASE LIKE :query ESCAPE '\\'")
            ->withParameters(['query' => '%' . SqlHelper::escapeLikePattern($query) . '%']);
    }
}

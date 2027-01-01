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
        $tags = [];
        foreach ($tagIds |> array_unique(...) |> array_values(...) |> array_chunk(?, 500) as $chunk) {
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

    /** @return list<string> */
    private function findSuggestedTagNames(string $normalizedQuery): array
    {
        if ($normalizedQuery === '') {
            return [];
        }

        $parameters = ['query' => '%' . SqlHelper::escapeLikePattern($normalizedQuery) . '%'];
        $reservedPlaceholders = [];
        foreach (MetaTag::names() as $index => $reservedName) {
            $parameterName = 'reserved_' . $index;
            $reservedPlaceholders[] = ':' . $parameterName;
            $parameters[$parameterName] = $reservedName;
        }

        $criteria = new QueryCriteria();
        $criteria->select(TagEntity::class)
            ->andWhereRaw("name COLLATE NOCASE LIKE :query ESCAPE '\\'")
            ->andWhereRaw('name COLLATE NOCASE NOT IN (' . implode(', ', $reservedPlaceholders) . ')')
            ->withParameters($parameters)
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

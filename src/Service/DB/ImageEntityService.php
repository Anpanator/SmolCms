<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Constant\ImageOrientation;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\MetaTag;
use SmolCms\Data\Constant\MetaTagComparison;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Image\ImageProcessingPolicy;
use SmolCms\Service\Image\ImageTagFilter;
use SmolCms\Service\Image\MetaTagCondition;
use SmolCms\Service\Tag\TagAssociationService;

readonly class ImageEntityService extends EntityService
{
    public function __construct(
        PDO                      $pdo,
        CaseConverter            $caseConverter,
        QueryBuilder             $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private TagAssociationService $tagAssociationService,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    public function findOneById(int $id): ?ImageEntity
    {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id])
            ->maxResults(1);
        $result = $this->execute($qc);
        return $result[0] ?? null;
    }

    /**
     * @param list<int> $imageIds
     * @return array<int, ImageEntity> Keyed by image ID.
     */
    public function findByIds(array $imageIds): array
    {
        if ($imageIds === []) {
            return [];
        }

        $result = [];
        foreach ($imageIds |> array_unique(...) |> array_values(...) |> array_chunk(?, 500) as $chunk) {
            $placeholders = [];
            $parameters = [];
            foreach ($chunk as $index => $imageId) {
                $parameterName = 'image_id_' . $index;
                $placeholders[] = ':' . $parameterName;
                $parameters[$parameterName] = $imageId;
            }

            $criteria = new QueryCriteria();
            $criteria->select(ImageEntity::class)
                ->andWhereRaw('id IN (' . implode(', ', $placeholders) . ')')
                ->withParameters($parameters);

            foreach ($this->execute($criteria) ?? [] as $image) {
                $imageId = $image->getId();
                if ($imageId !== null) {
                    $result[$imageId] = $image;
                }
            }
        }
        return $result;
    }

    /**
     * All image records that reference a content-addressed sample file,
     * ordered by id so callers resolve visibility deterministically.
     *
     * @return list<ImageEntity>
     */
    public function findAllBySampleFilename(string $sampleFilename): array
    {
        return $this->findAllByColumn('sample_filename', $sampleFilename);
    }

    /**
     * All image records that reference a content-addressed download file,
     * ordered by id so callers resolve visibility deterministically.
     *
     * @return list<ImageEntity>
     */
    public function findAllByDownloadFilename(string $downloadFilename): array
    {
        return $this->findAllByColumn('download_filename', $downloadFilename);
    }

    public function hasThumbFilenameReference(string $thumbFilename): bool
    {
        return $this->hasFilenameReference('thumb_filename', $thumbFilename);
    }

    public function hasSampleFilenameReference(string $sampleFilename): bool
    {
        return $this->hasFilenameReference('sample_filename', $sampleFilename);
    }

    public function hasDownloadFilenameReference(string $downloadFilename): bool
    {
        return $this->hasFilenameReference('download_filename', $downloadFilename);
    }

    /**
     * File names of every variant still referenced by an image record, including
     * rows queued for deletion so their files can be restored.
     *
     * @return list<string>
     */
    public function findReferencedVariantFileNames(ImageFileVariant $variant): array
    {
        $column = match ($variant) {
            ImageFileVariant::THUMB => 'thumb_filename',
            ImageFileVariant::SAMPLE => 'sample_filename',
            ImageFileVariant::DOWNLOAD => 'download_filename',
            ImageFileVariant::ORIGINAL => throw new InvalidArgumentException(
                'Original files are referenced by checksum, not by variant filename.'
            ),
        };

        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn($column, QueryCriteria::OPERATOR_IS_NOT_NULL);
        $entities = $this->execute($qc) ?? [];
        $fileNames = [];
        foreach ($entities as $entity) {
            $fileName = match ($variant) {
                ImageFileVariant::THUMB => $entity->getThumbFilename(),
                ImageFileVariant::SAMPLE => $entity->getSampleFilename(),
                ImageFileVariant::DOWNLOAD => $entity->getDownloadFilename(),
                ImageFileVariant::ORIGINAL => null,
            };
            if ($fileName !== null) {
                $fileNames[$fileName] = true;
            }
        }
        return array_keys($fileNames);
    }

    /**
     * Finds an image record by the SHA-256 checksum of its original bytes.
     * The checksum alone identifies the content, regardless of its extension.
     */
    public function findOneByChecksum(string $checksum): ?ImageEntity
    {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn('checksum', QueryCriteria::OPERATOR_EQUALS, 'checksum')
            ->withParameters(['checksum' => $checksum])
            ->maxResults(1);
        $result = $this->execute($qc);
        return $result[0] ?? null;
    }

    /**
     * Finds all image records that refer to the same content-addressed original.
     *
     * @return list<ImageEntity>
     */
    public function findByOriginalChecksum(string $checksum, string $extension): array
    {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn('checksum', QueryCriteria::OPERATOR_EQUALS, 'checksum')
            ->andWhereColumn('original_extension', QueryCriteria::OPERATOR_EQUALS, 'original_extension')
            ->withParameters([
                'checksum' => $checksum,
                'original_extension' => $extension,
            ]);
        return $this->execute($qc) ?? [];
    }

    /**
     * File names of originals that must be kept because at least one matching
     * record is queued, pending, or only partially processed.
     *
     * @return list<string>
     */
    public function findRetainedOriginalFileNames(): array
    {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $group->andWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'pending_status')
                    ->orWhereColumn('thumb_filename', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('sample_filename', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('download_filename', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('width', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('height', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('format', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('file_size', QueryCriteria::OPERATOR_IS_NULL);
            })
            ->withParameters(['pending_status' => ImageStatus::PENDING->value]);
        $entities = $this->execute($qc) ?? [];
        $fileNames = [];
        foreach ($entities as $entity) {
            $fileNames[$entity->getChecksum() . '.' . $entity->getOriginalExtension()] = true;
        }
        return array_keys($fileNames);
    }

    /**
     * @param ImageStatus $status
     * @param int|null $limit
     * @param bool $includeDeleted Whether images queued for deletion are included
     * @return array<ImageEntity>
     */
    public function findByStatus(ImageStatus $status, ?int $limit = null, bool $includeDeleted = false): array
    {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'status')
            ->withParameters(['status' => $status->value])
            ->orderByColumn('upload_date');
        if (!$includeDeleted) {
            $qc->andWhereColumn('deleted_at', QueryCriteria::OPERATOR_IS_NULL);
        }
        if ($limit !== null) {
            $qc->maxResults($limit);
        }
        $result = $this->execute($qc);
        return $result ?? [];
    }

    /**
     * Images waiting for moderation, oldest first, capped to the given queue size.
     * Images that a moderator has already queued for deletion are no longer part
     * of the review queue.
     *
     * @return array<ImageEntity>
     */
    public function findReviewQueue(int $maxResults): array
    {
        if ($maxResults < 1) {
            return [];
        }
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'status')
            ->andWhereColumn('deleted_at', QueryCriteria::OPERATOR_IS_NULL)
            ->withParameters(['status' => ImageStatus::PENDING_REVIEW->value])
            ->orderByColumn('upload_date')
            ->maxResults($maxResults);
        return $this->execute($qc) ?? [];
    }

    /**
     * Images queued for deletion, most recently queued first, capped to the given
     * queue size.
     *
     * @return array<ImageEntity>
     */
    public function findDeletionQueue(int $maxResults): array
    {
        if ($maxResults < 1) {
            return [];
        }
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn('deleted_at', QueryCriteria::OPERATOR_IS_NOT_NULL)
            ->orderByColumn('deleted_at', QueryCriteria::ORDER_DESC)
            ->orderByColumn('id', QueryCriteria::ORDER_DESC)
            ->maxResults($maxResults);
        return $this->execute($qc) ?? [];
    }

    /**
     * Checksums from the given list that already exist in the image table.
     * One query covers a whole upload batch.
     *
     * @param list<string> $checksums
     * @return list<string>
     */
    public function findExistingChecksums(array $checksums): array
    {
        $checksums = $checksums
            |> array_filter(?, static fn(string $checksum): bool => $checksum !== '')
            |> array_unique(...)
            |> array_values(...);
        if ($checksums === []) {
            return [];
        }

        $placeholders = [];
        $parameters = [];
        foreach ($checksums as $index => $checksum) {
            $parameterName = 'checksum_' . $index;
            $placeholders[] = ':' . $parameterName;
            $parameters[$parameterName] = $checksum;
        }

        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereRaw('checksum IN (' . implode(', ', $placeholders) . ')')
            ->withParameters($parameters);
        $existing = $this->execute($qc) ?? [];

        return array_map(
            static fn(ImageEntity $entity): string => $entity->getChecksum(),
            $existing,
        );
    }

    /**
     * Page of accepted images, newest first. Optionally restricted to images that
     * carry every requested tag and/or have the given rating.
     *
     * @param list<string> $tagNames
     * @return array<ImageEntity>
     */
    public function findAcceptedPage(
        int             $limit,
        int             $offset,
        array           $tagNames = [],
        ?ImageRating    $rating = null,
        ?ImageTagFilter $tagFilter = null,
    ): array
    {
        $ratings = self::resolveRatings($rating, null);
        if ($ratings === [] || $tagFilter?->matchesNothing() === true) {
            return [];
        }
        return $this->findAcceptedPageWithRatings($limit, $offset, $tagNames, $ratings, $tagFilter);
    }

    /**
     * Page of accepted images and pending-review images visible to this viewer,
     * newest first. MOD+ viewers can include all pending-review images; other
     * viewers can include only their own. Anonymous viewers only see accepted
     * images rated safe or questionable.
     *
     * The accepted-only case reuses the status/date or rating/date index. When
     * pending-review rows join the page, one ordered query uses
     * idx_image_visible_upload_date and returns only the requested page; the
     * status/user predicate is applied while the index order is scanned, so no
     * rows are merged or sorted in PHP.
     *
     * @param list<string> $tagNames
     * @return array<ImageEntity>
     */
    public function findVisiblePage(
        int             $limit,
        int             $offset,
        array           $tagNames = [],
        ?int            $viewerId = null,
        bool            $includeAllPending = false,
        ?ImageRating    $rating = null,
        ?ImageTagFilter $tagFilter = null,
    ): array {
        if ($limit < 1 || $offset > PHP_INT_MAX - $limit || $tagFilter?->matchesNothing() === true) {
            return [];
        }
        $visibleRatings = $viewerId === null ? ImageAccessPolicy::anonymousVisibleRatings() : null;
        $ratings = self::resolveRatings($rating, $visibleRatings);
        if ($ratings === []) {
            return [];
        }
        if (!$includeAllPending && $viewerId === null) {
            return $this->findAcceptedPageWithRatings($limit, $offset, $tagNames, $ratings, $tagFilter);
        }

        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn('deleted_at', QueryCriteria::OPERATOR_IS_NULL)
            ->orderByColumn('upload_date', QueryCriteria::ORDER_DESC)
            ->orderByColumn('id', QueryCriteria::ORDER_DESC)
            ->maxResults($limit)
            ->skipResults($offset);
        self::applyVisibleFilter($qc, $tagNames, $viewerId, $includeAllPending, $ratings, $tagFilter);
        return $this->execute($qc) ?? [];
    }

    /**
     * Recent processed images belonging to one user, newest first.
     *
     * @param list<ImageStatus> $statuses
     * @param list<ImageRating>|null $allowedRatings Optional rating restriction (anonymous profiles).
     * @return list<ImageEntity>
     */
    public function findRecentByUser(
        int           $userId,
        int           $limit,
        array         $statuses,
        ?array        $allowedRatings = null,
    ): array
    {
        if ($limit < 1 || $statuses === [] || $allowedRatings === []) {
            return [];
        }

        $parameters = ['user_id' => $userId];
        $statusPlaceholders = [];
        foreach (array_values($statuses) as $index => $status) {
            $parameterName = 'status_' . $index;
            $statusPlaceholders[] = ':' . $parameterName;
            $parameters[$parameterName] = $status->value;
        }

        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->andWhereColumn('thumb_filename', QueryCriteria::OPERATOR_IS_NOT_NULL)
            ->andWhereColumn('deleted_at', QueryCriteria::OPERATOR_IS_NULL)
            ->andWhereRaw('status IN (' . implode(', ', $statusPlaceholders) . ')')
            ->orderByColumn('upload_date', QueryCriteria::ORDER_DESC)
            ->orderByColumn('id', QueryCriteria::ORDER_DESC)
            ->maxResults($limit);
        self::applyRatingFilter($qc, $allowedRatings, $parameters);
        $qc->withParameters($parameters);

        return $this->execute($qc) ?? [];
    }

    /**
     * Total number of accepted images, optionally restricted to images that carry
     * every requested tag and/or have the given rating.
     *
     * @param list<string> $tagNames
     */
    public function countAccepted(
        array           $tagNames = [],
        ?ImageRating    $rating = null,
        ?ImageTagFilter $tagFilter = null,
    ): int
    {
        $ratings = self::resolveRatings($rating, null);
        if ($ratings === [] || $tagFilter?->matchesNothing() === true) {
            return 0;
        }
        return $this->countAcceptedWithRatings($tagNames, $ratings, $tagFilter);
    }

    /**
     * Total accepted and visible pending-review images, optionally restricted to
     * images that carry every requested tag and/or have the given rating.
     * Anonymous viewers only count accepted images rated safe or questionable.
     *
     * @param list<string> $tagNames
     */
    public function countVisible(
        array           $tagNames = [],
        ?int            $viewerId = null,
        bool            $includeAllPending = false,
        ?ImageRating    $rating = null,
        ?ImageTagFilter $tagFilter = null,
    ): int {
        $visibleRatings = $viewerId === null ? ImageAccessPolicy::anonymousVisibleRatings() : null;
        $ratings = self::resolveRatings($rating, $visibleRatings);
        if ($ratings === [] || $tagFilter?->matchesNothing() === true) {
            return 0;
        }
        $total = $this->countAcceptedWithRatings($tagNames, $ratings, $tagFilter);
        if ($includeAllPending) {
            $total += $this->countPending($tagNames, null, $ratings, $tagFilter);
        } elseif ($viewerId !== null) {
            $total += $this->countPending($tagNames, $viewerId, $ratings, $tagFilter);
        }
        return $total;
    }

    /**
     * Nearest image id above the given one the viewer can open in the image
     * detail view, or null when no accessible image exists above it.
     */
    public function findNextAccessibleId(int $fromId, ?int $viewerId, bool $canAccessAll): ?int
    {
        return $this->findAccessibleNeighborId($fromId, true, $viewerId, $canAccessAll);
    }

    /**
     * Nearest image id below the given one the viewer can open in the image
     * detail view, or null when no accessible image exists below it.
     */
    public function findPreviousAccessibleId(int $fromId, ?int $viewerId, bool $canAccessAll): ?int
    {
        return $this->findAccessibleNeighborId($fromId, false, $viewerId, $canAccessAll);
    }

    private function findAccessibleNeighborId(
        int  $fromId,
        bool $next,
        ?int $viewerId,
        bool $canAccessAll,
    ): ?int
    {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn(
                'id',
                $next ? QueryCriteria::OPERATOR_GREATER_THAN : QueryCriteria::OPERATOR_LESS_THAN,
                'from_id',
            )
            ->orderByColumn('id', $next ? QueryCriteria::ORDER_ASC : QueryCriteria::ORDER_DESC)
            ->maxResults(1);

        $parameters = ['from_id' => $fromId];
        $qc->andWhereColumn('deleted_at', QueryCriteria::OPERATOR_IS_NULL);
        if (!$canAccessAll) {
            $qc->andWhereGroup(static function (QueryCriteria $group) use ($viewerId): void {
                $group->andWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'accepted_status');
                if ($viewerId !== null) {
                    $group->orWhereGroup(static function (QueryCriteria $pendingGroup): void {
                        $pendingGroup
                            ->andWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'pending_review_status')
                            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'viewer_id');
                    });
                }
            });
            $parameters['accepted_status'] = ImageStatus::ACCEPTED->value;
            if ($viewerId !== null) {
                $parameters['pending_review_status'] = ImageStatus::PENDING_REVIEW->value;
                $parameters['viewer_id'] = $viewerId;
            }
        }
        if ($viewerId === null) {
            self::applyRatingFilter($qc, ImageAccessPolicy::anonymousVisibleRatings(), $parameters);
        }
        $qc->withParameters($parameters);

        $entity = ($this->execute($qc) ?? [])[0] ?? null;
        return $entity?->getId();
    }

    public function findRandomTagmeImage(): ?ImageEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ImageEntity::class)
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $group->andWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'accepted_status')
                    ->orWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'pending_review_status');
            })
            ->andWhereColumn('deleted_at', QueryCriteria::OPERATOR_IS_NULL)
            ->andWhereRaw(
                'id IN (SELECT it.image_id FROM image_tag it '
                . 'INNER JOIN tag t ON t.id = it.tag_id '
                . 'WHERE t.name COLLATE NOCASE = :tag_name)'
            )
            ->withParameters([
                'accepted_status' => ImageStatus::ACCEPTED->value,
                'pending_review_status' => ImageStatus::PENDING_REVIEW->value,
                'tag_name' => 'tagme',
            ])
            ->orderByRaw('RANDOM()')
            ->maxResults(1);

        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    /**
     * Next image rows the processing worker still needs to handle: pending uploads
     * and partially written records, oldest first. Fully processed, queued,
     * quarantined, and backoff-delayed rows are excluded.
     *
     * @return list<ImageEntity>
     */
    public function findProcessableImages(int $limit): array
    {
        if ($limit < 1) {
            return [];
        }
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn('deleted_at', QueryCriteria::OPERATOR_IS_NULL)
            ->andWhereColumn('processing_quarantined_at', QueryCriteria::OPERATOR_IS_NULL)
            ->andWhereColumn(
                'processing_attempts',
                QueryCriteria::OPERATOR_LESS_THAN,
                'max_processing_attempts',
            )
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $group->andWhereColumn('processing_next_attempt_at', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn(
                        'processing_next_attempt_at',
                        QueryCriteria::OPERATOR_LESS_THAN_OR_EQUALS,
                        'processing_now',
                    );
            })
            ->andWhereGroup(static function (QueryCriteria $group): void {
                $group->andWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'pending_status')
                    ->orWhereColumn('thumb_filename', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('sample_filename', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('download_filename', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('width', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('height', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('format', QueryCriteria::OPERATOR_IS_NULL)
                    ->orWhereColumn('file_size', QueryCriteria::OPERATOR_IS_NULL);
            })
            ->withParameters([
                'pending_status' => ImageStatus::PENDING->value,
                'max_processing_attempts' => ImageProcessingPolicy::MAX_PROCESSING_ATTEMPTS,
                'processing_now' => (new DateTime())->format(DateTimeFormat::SQL),
            ])
            ->orderByColumn('upload_date')
            ->orderByColumn('id')
            ->maxResults($limit);
        return $this->execute($qc) ?? [];
    }

    /**
     * Finds images whose variants were saved by the processing worker.
     * These rows are also used to retry original-file cleanup after a worker interruption.
     *
     * @return array<ImageEntity>
     */
    public function findProcessedImages(): array
    {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn('status', QueryCriteria::OPERATOR_NOT_EQUALS, 'pendingStatus')
            ->andWhereColumn('thumb_filename', QueryCriteria::OPERATOR_IS_NOT_NULL)
            ->andWhereColumn('sample_filename', QueryCriteria::OPERATOR_IS_NOT_NULL)
            ->andWhereColumn('download_filename', QueryCriteria::OPERATOR_IS_NOT_NULL)
            ->withParameters(['pendingStatus' => ImageStatus::PENDING->value])
            ->orderByColumn('upload_date');
        $result = $this->execute($qc);
        return $result ?? [];
    }

    public function hasOtherImageReference(ImageEntity $image, ImageFileVariant $variant): bool
    {
        $imageId = $image->getId();
        if ($imageId === null) {
            return false;
        }

        $criteria = new QueryCriteria();
        $criteria->select(ImageEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_NOT_EQUALS, 'image_id')
            ->maxResults(1);
        $parameters = ['image_id' => $imageId];

        switch ($variant) {
            case ImageFileVariant::ORIGINAL:
                $criteria->andWhereColumn('checksum', QueryCriteria::OPERATOR_EQUALS, 'checksum')
                    ->andWhereColumn('original_extension', QueryCriteria::OPERATOR_EQUALS, 'original_extension');
                $parameters['checksum'] = $image->getChecksum();
                $parameters['original_extension'] = $image->getOriginalExtension();
                break;
            case ImageFileVariant::THUMB:
                $filename = $image->getThumbFilename();
                if ($filename === null) {
                    return false;
                }
                $criteria->andWhereColumn('thumb_filename', QueryCriteria::OPERATOR_EQUALS, 'filename');
                $parameters['filename'] = $filename;
                break;
            case ImageFileVariant::SAMPLE:
                $filename = $image->getSampleFilename();
                if ($filename === null) {
                    return false;
                }
                $criteria->andWhereColumn('sample_filename', QueryCriteria::OPERATOR_EQUALS, 'filename');
                $parameters['filename'] = $filename;
                break;
            case ImageFileVariant::DOWNLOAD:
                $filename = $image->getDownloadFilename();
                if ($filename === null) {
                    return false;
                }
                $criteria->andWhereColumn('download_filename', QueryCriteria::OPERATOR_EQUALS, 'filename');
                $parameters['filename'] = $filename;
                break;
        }

        $criteria->withParameters($parameters);
        return ($this->execute($criteria) ?? []) !== [];
    }

    public function deleteById(int $id): void
    {
        $this->withinTransaction(function () use ($id): void {
            $this->tagAssociationService->detachAllFromImage($id);

            $qc = new QueryCriteria();
            $qc->delete(ImageEntity::class)
                ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
                ->withParameters(['id' => $id]);
            $this->execute($qc);
        });
    }

    /**
     * Visibility predicate for the merged page query: accepted rows, plus either
     * all pending-review rows or only the viewer's own pending-review rows.
     *
     * @param list<string> $tagNames
     * @param list<ImageRating>|null $ratings
     */
    private static function applyVisibleFilter(
        QueryCriteria $qc,
        array $tagNames,
        ?int $viewerId,
        bool $includeAllPending,
        ?array $ratings,
        ?ImageTagFilter $tagFilter,
    ): void {
        $parameters = [
            'accepted_status' => ImageStatus::ACCEPTED->value,
            'pending_status' => ImageStatus::PENDING_REVIEW->value,
        ];
        $qc->andWhereGroup(static function (QueryCriteria $group) use ($includeAllPending): void {
            $group->andWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'accepted_status');
            if ($includeAllPending) {
                $group->orWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'pending_status');
                return;
            }
            $group->orWhereGroup(static function (QueryCriteria $pending): void {
                $pending->andWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'pending_status')
                    ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'viewer_id');
            });
        });
        if (!$includeAllPending) {
            $parameters['viewer_id'] = $viewerId;
        }
        self::applyTagFilter($qc, $tagNames, $parameters);
        self::applyRatingFilter($qc, $ratings, $parameters);
        self::applySearchFilter($qc, $tagFilter, $parameters);
        $qc->withParameters($parameters);
    }

    /** @param list<ImageRating>|null $ratings */
    private static function applyAcceptedFilter(
        QueryCriteria $qc,
        array $tagNames,
        ?array $ratings,
        ?ImageTagFilter $tagFilter,
    ): void
    {
        $parameters = ['status' => ImageStatus::ACCEPTED->value];
        $qc->andWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'status')
            ->andWhereColumn('deleted_at', QueryCriteria::OPERATOR_IS_NULL);
        self::applyTagFilter($qc, $tagNames, $parameters);
        self::applyRatingFilter($qc, $ratings, $parameters);
        self::applySearchFilter($qc, $tagFilter, $parameters);
        $qc->withParameters($parameters);
    }

    /**
     * @param list<string> $tagNames
     * @param list<ImageRating>|null $ratings
     */
    private static function applyPendingFilter(
        QueryCriteria $qc,
        array $tagNames,
        ?int $viewerId,
        ?array $ratings,
        ?ImageTagFilter $tagFilter,
    ): void {
        $parameters = ['status' => ImageStatus::PENDING_REVIEW->value];
        $qc->andWhereColumn('status', QueryCriteria::OPERATOR_EQUALS, 'status')
            ->andWhereColumn('deleted_at', QueryCriteria::OPERATOR_IS_NULL);
        if ($viewerId !== null) {
            $qc->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'viewer_id');
            $parameters['viewer_id'] = $viewerId;
        }
        self::applyTagFilter($qc, $tagNames, $parameters);
        self::applyRatingFilter($qc, $ratings, $parameters);
        self::applySearchFilter($qc, $tagFilter, $parameters);
        $qc->withParameters($parameters);
    }

    /**
     * Resolves an explicit rating filter against optional viewer visibility
     * restrictions. Null means no rating predicate, an empty list means no row
     * can match.
     *
     * @param list<ImageRating>|null $allowedRatings
     * @return list<ImageRating>|null
     */
    private static function resolveRatings(?ImageRating $rating, ?array $allowedRatings): ?array
    {
        if ($rating !== null && $allowedRatings !== null) {
            return in_array($rating, $allowedRatings, true) ? [$rating] : [];
        }
        if ($rating !== null) {
            return [$rating];
        }
        return $allowedRatings;
    }

    /**
     * @param list<ImageRating>|null $ratings
     * @param array<string, mixed> $parameters
     */
    private static function applyRatingFilter(QueryCriteria $qc, ?array $ratings, array &$parameters): void
    {
        if ($ratings === null) {
            return;
        }
        if (count($ratings) === 1) {
            $qc->andWhereColumn('rating', QueryCriteria::OPERATOR_EQUALS, 'rating');
            $parameters['rating'] = $ratings[0]->value;
            return;
        }

        $placeholders = [];
        foreach (array_values($ratings) as $index => $rating) {
            $parameterName = 'rating_' . $index;
            $placeholders[] = ':' . $parameterName;
            $parameters[$parameterName] = $rating->value;
        }
        $qc->andWhereRaw('rating IN (' . implode(', ', $placeholders) . ')');
    }

    /** @param list<ImageRating>|null $ratings */
    private function findAcceptedPageWithRatings(
        int $limit,
        int $offset,
        array $tagNames,
        ?array $ratings,
        ?ImageTagFilter $tagFilter,
    ): array {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->orderByColumn('upload_date', QueryCriteria::ORDER_DESC)
            ->orderByColumn('id', QueryCriteria::ORDER_DESC)
            ->maxResults($limit)
            ->skipResults($offset);
        self::applyAcceptedFilter($qc, $tagNames, $ratings, $tagFilter);
        return $this->execute($qc) ?? [];
    }

    /** @param list<ImageRating>|null $ratings */
    private function countAcceptedWithRatings(
        array $tagNames,
        ?array $ratings,
        ?ImageTagFilter $tagFilter,
    ): int
    {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class);
        self::applyAcceptedFilter($qc, $tagNames, $ratings, $tagFilter);
        return $this->countResults($qc);
    }

    /**
     * @param list<string> $tagNames
     * @param array<string, mixed> $parameters
     */
    private static function applyTagFilter(QueryCriteria $qc, array $tagNames, array &$parameters): void
    {
        if ($tagNames === []) {
            return;
        }

        $placeholders = [];
        foreach (array_values($tagNames) as $index => $tagName) {
            $parameterName = 'tag_' . $index;
            $placeholders[] = ':' . $parameterName;
            $parameters[$parameterName] = $tagName;
        }
        $parameters['tag_count'] = count($tagNames);
        $qc->andWhereRaw('id IN ('
            . 'SELECT it.image_id FROM image_tag it '
            . 'INNER JOIN tag t ON t.id = it.tag_id '
            . 'WHERE t.name COLLATE NOCASE IN (' . implode(', ', $placeholders) . ') '
            . 'GROUP BY it.image_id HAVING COUNT(DISTINCT it.tag_id) = :tag_count'
            . ')');
    }

    /** @param array<string, mixed> $parameters */
    private static function applySearchFilter(
        QueryCriteria $qc,
        ?ImageTagFilter $tagFilter,
        array &$parameters,
    ): void {
        if ($tagFilter === null) {
            return;
        }
        if ($tagFilter->matchesNothing()) {
            $qc->andWhereRaw('0 = 1');
            return;
        }
        self::applyFilterTagPredicates($qc, $tagFilter->tags, $tagFilter->excludedTags, $parameters);
        foreach ($tagFilter->metaTagConditions as $index => $condition) {
            self::applyMetaTagCondition($qc, $condition, $index, $parameters);
        }
    }

    /**
     * @param list<string> $tags
     * @param list<string> $excludedTags
     * @param array<string, mixed> $parameters
     */
    private static function applyFilterTagPredicates(
        QueryCriteria $qc,
        array $tags,
        array $excludedTags,
        array &$parameters,
    ): void {
        if ($tags !== []) {
            $placeholders = [];
            foreach (array_values($tags) as $index => $tagName) {
                $parameterName = 'filter_tag_' . $index;
                $placeholders[] = ':' . $parameterName;
                $parameters[$parameterName] = $tagName;
            }
            $parameters['filter_tag_count'] = count($tags);
            $qc->andWhereRaw('id IN ('
                . 'SELECT it.image_id FROM image_tag it '
                . 'INNER JOIN tag t ON t.id = it.tag_id '
                . 'WHERE t.name COLLATE NOCASE IN (' . implode(', ', $placeholders) . ') '
                . 'GROUP BY it.image_id HAVING COUNT(DISTINCT it.tag_id) = :filter_tag_count'
                . ')');
        }
        if ($excludedTags !== []) {
            $placeholders = [];
            foreach (array_values($excludedTags) as $index => $tagName) {
                $parameterName = 'filter_excluded_tag_' . $index;
                $placeholders[] = ':' . $parameterName;
                $parameters[$parameterName] = $tagName;
            }
            $qc->andWhereRaw('id NOT IN ('
                . 'SELECT it.image_id FROM image_tag it '
                . 'INNER JOIN tag t ON t.id = it.tag_id '
                . 'WHERE t.name COLLATE NOCASE IN (' . implode(', ', $placeholders) . ')'
                . ')');
        }
    }

    /** @param array<string, mixed> $parameters */
    private static function applyMetaTagCondition(
        QueryCriteria $qc,
        MetaTagCondition $condition,
        int $index,
        array &$parameters,
    ): void {
        match ($condition->metaTag) {
            MetaTag::RATING => self::applyRatingMetaCondition($qc, $condition, $index, $parameters),
            MetaTag::ID => self::applyIntegerMetaCondition($qc, $condition, $index, 'id', false, $parameters),
            MetaTag::DATE => self::applyDateMetaCondition($qc, $condition, $index, $parameters),
            MetaTag::ORIENTATION => self::applyOrientationMetaCondition($qc, $condition),
            MetaTag::WIDTH => self::applyIntegerMetaCondition($qc, $condition, $index, 'width', true, $parameters),
            MetaTag::HEIGHT => self::applyIntegerMetaCondition($qc, $condition, $index, 'height', true, $parameters),
        };
    }

    /** @param array<string, mixed> $parameters */
    private static function applyRatingMetaCondition(
        QueryCriteria $qc,
        MetaTagCondition $condition,
        int $index,
        array &$parameters,
    ): void {
        if (!$condition->value instanceof ImageRating) {
            throw new InvalidArgumentException('Rating filter value must be an ImageRating.');
        }
        $parameterName = "filter_meta_{$index}_value";
        $parameters[$parameterName] = $condition->value->value;
        if (!$condition->negated) {
            $qc->andWhereColumn('rating', QueryCriteria::OPERATOR_EQUALS, $parameterName);
            return;
        }
        $qc->andWhereGroup(static function (QueryCriteria $group) use ($parameterName): void {
            $group->andWhereColumn('rating', QueryCriteria::OPERATOR_IS_NULL)
                ->orWhereColumn('rating', QueryCriteria::OPERATOR_NOT_EQUALS, $parameterName);
        });
    }

    /** @param array<string, mixed> $parameters */
    private static function applyIntegerMetaCondition(
        QueryCriteria $qc,
        MetaTagCondition $condition,
        int $index,
        string $column,
        bool $nullable,
        array &$parameters,
    ): void {
        if (!is_int($condition->value)) {
            throw new InvalidArgumentException('Integer filter value must be an int.');
        }
        $parameterName = "filter_meta_{$index}_value";
        $parameters[$parameterName] = $condition->value;
        if (!$condition->negated) {
            $qc->andWhereColumn($column, self::comparisonOperator($condition->comparison), $parameterName);
            return;
        }

        $operator = self::invertedComparisonOperator($condition->comparison);
        if (!$nullable) {
            $qc->andWhereColumn($column, $operator, $parameterName);
            return;
        }
        $qc->andWhereGroup(static function (QueryCriteria $group) use ($column, $operator, $parameterName): void {
            $group->andWhereColumn($column, $operator, $parameterName)
                ->orWhereColumn($column, QueryCriteria::OPERATOR_IS_NULL);
        });
    }

    /** @param array<string, mixed> $parameters */
    private static function applyDateMetaCondition(
        QueryCriteria $qc,
        MetaTagCondition $condition,
        int $index,
        array &$parameters,
    ): void {
        if (!is_string($condition->value)) {
            throw new InvalidArgumentException('Date filter value must be a string.');
        }
        $day = DateTimeImmutable::createFromFormat(
            '!' . DateTimeFormat::DATE,
            $condition->value,
            new DateTimeZone('UTC'),
        );
        if ($day === false) {
            throw new InvalidArgumentException('Date filter value must be a valid calendar date.');
        }
        $dayStart = $day->format(DateTimeFormat::SQL);
        $nextDayStart = $day->modify('+1 day')->format(DateTimeFormat::SQL);

        if ($condition->comparison === MetaTagComparison::EQUALS) {
            $startParameter = "filter_meta_{$index}_start";
            $endParameter = "filter_meta_{$index}_end";
            $parameters[$startParameter] = $dayStart;
            $parameters[$endParameter] = $nextDayStart;
            if ($condition->negated) {
                $qc->andWhereGroup(static function (QueryCriteria $group) use ($startParameter, $endParameter): void {
                    $group->andWhereColumn('upload_date', QueryCriteria::OPERATOR_LESS_THAN, $startParameter)
                        ->orWhereColumn('upload_date', QueryCriteria::OPERATOR_GREATER_THAN_OR_EQUALS, $endParameter);
                });
                return;
            }
            $qc->andWhereGroup(static function (QueryCriteria $group) use ($startParameter, $endParameter): void {
                $group->andWhereColumn('upload_date', QueryCriteria::OPERATOR_GREATER_THAN_OR_EQUALS, $startParameter)
                    ->andWhereColumn('upload_date', QueryCriteria::OPERATOR_LESS_THAN, $endParameter);
            });
            return;
        }

        $parameterName = "filter_meta_{$index}_value";
        $parameters[$parameterName] = $dayStart;
        $operator = $condition->negated
            ? self::invertedComparisonOperator($condition->comparison)
            : self::comparisonOperator($condition->comparison);
        $qc->andWhereColumn('upload_date', $operator, $parameterName);
    }

    private static function applyOrientationMetaCondition(
        QueryCriteria $qc,
        MetaTagCondition $condition,
    ): void {
        if (!$condition->value instanceof ImageOrientation) {
            throw new InvalidArgumentException('Orientation filter value must be an ImageOrientation.');
        }
        if (!$condition->negated) {
            $expression = match ($condition->value) {
                ImageOrientation::LANDSCAPE => 'width > height',
                ImageOrientation::PORTRAIT => 'height > width',
            };
            $qc->andWhereRaw($expression);
            return;
        }

        $qc->andWhereGroup(static function (QueryCriteria $group) use ($condition): void {
            $group->andWhereColumn('width', QueryCriteria::OPERATOR_IS_NULL)
                ->orWhereColumn('height', QueryCriteria::OPERATOR_IS_NULL);
            if ($condition->value === ImageOrientation::LANDSCAPE) {
                $group->orWhereRaw('width <= height');
                return;
            }
            $group->orWhereRaw('height <= width');
        });
    }

    private static function comparisonOperator(MetaTagComparison $comparison): string
    {
        return match ($comparison) {
            MetaTagComparison::EQUALS => QueryCriteria::OPERATOR_EQUALS,
            MetaTagComparison::LESS_THAN => QueryCriteria::OPERATOR_LESS_THAN,
            MetaTagComparison::GREATER_THAN => QueryCriteria::OPERATOR_GREATER_THAN,
        };
    }

    private static function invertedComparisonOperator(MetaTagComparison $comparison): string
    {
        return match ($comparison) {
            MetaTagComparison::EQUALS => QueryCriteria::OPERATOR_NOT_EQUALS,
            MetaTagComparison::LESS_THAN => QueryCriteria::OPERATOR_GREATER_THAN_OR_EQUALS,
            MetaTagComparison::GREATER_THAN => QueryCriteria::OPERATOR_LESS_THAN_OR_EQUALS,
        };
    }

    /**
     * @param list<string> $tagNames
     * @param list<ImageRating>|null $ratings
     */
    private function countPending(
        array $tagNames,
        ?int $viewerId,
        ?array $ratings = null,
        ?ImageTagFilter $tagFilter = null,
    ): int {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class);
        self::applyPendingFilter($qc, $tagNames, $viewerId, $ratings, $tagFilter);
        return $this->countResults($qc);
    }

    private function hasFilenameReference(string $column, string $filename): bool
    {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn($column, QueryCriteria::OPERATOR_EQUALS, $column)
            ->withParameters([$column => $filename])
            ->maxResults(1);
        return ($this->execute($qc) ?? []) !== [];
    }

    /** @return list<ImageEntity> */
    private function findAllByColumn(string $column, string $value): array
    {
        $qc = new QueryCriteria();
        $qc->select(ImageEntity::class)
            ->andWhereColumn($column, QueryCriteria::OPERATOR_EQUALS, $column)
            ->withParameters([$column => $value])
            ->orderByColumn('id', QueryCriteria::ORDER_ASC);
        return $this->execute($qc) ?? [];
    }
}

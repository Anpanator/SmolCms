<?php
declare(strict_types=1);

namespace SmolCms\Service\Image;

use InvalidArgumentException;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\RouteEnum;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagName;
use SmolCms\Service\Tag\TagQueryService;

/**
 * Read-only queries for image display: builds the JSON-ready view data for the
 * home grid, the image detail view and the client-facing image sources.
 */
readonly class ImageQueryService
{
    public const int IMAGES_PER_PAGE = 20;

    private const string THUMBNAIL_URL_PREFIX = '/public/img/thumb/';

    public function __construct(
        private ImageEntityService    $imageEntityService,
        private UserService           $userService,
        private TagQueryService       $tagQueryService,
        private TagAssociationService $tagAssociationService,
    )
    {
    }

    /**
     * Visible-image page and tag cloud. The subquery matches every requested tag,
     * while the cloud is calculated only over the images returned on this page.
     *
     * @param list<string> $tagNames
     * @return array{images: list<array{id: int, thumbSrc: ?string, status: string}>, page: int, perPage: int, total: int, tags: list<array{name: string, imageCount: int}>}
     */
    public function getImagePage(
        int             $page = 1,
        array           $tagNames = [],
        ?int            $viewerId = null,
        bool            $includeAllPending = false,
        ?ImageRating    $rating = null,
        ?ImageTagFilter $tagFilter = null,
    ): array
    {
        if ($page < 1 || $page > intdiv(PHP_INT_MAX, self::IMAGES_PER_PAGE) + 1) {
            throw new InvalidArgumentException('Page must be a positive integer.');
        }

        $tagNames = self::deduplicateTagNames($tagNames);
        $tagFilter = $tagFilter ?? ImageTagFilter::empty();
        if ($tagNames !== []) {
            $tagFilter = $tagFilter->withTags($tagNames);
        }
        $offset = ($page - 1) * self::IMAGES_PER_PAGE;

        $total = $this->imageEntityService->countVisible(
            [],
            $viewerId,
            $includeAllPending,
            $rating,
            $tagFilter,
        );
        $images = [];
        foreach ($this->imageEntityService->findVisiblePage(
            self::IMAGES_PER_PAGE,
            $offset,
            [],
            $viewerId,
            $includeAllPending,
            $rating,
            $tagFilter,
        ) as $entity) {
            $images[] = [
                'id' => $entity->getId(),
                'thumbSrc' => $this->getThumbSrc($entity),
                'status' => $entity->getStatus()->value,
            ];
        }
        $imageIds = array_column($images, 'id');

        return [
            'images' => $images,
            'page' => $page,
            'perPage' => self::IMAGES_PER_PAGE,
            'total' => $total,
            'tags' => $this->tagQueryService->getTopTagsForImages($imageIds, self::IMAGES_PER_PAGE),
        ];
    }

    /**
     * Recent thumbnail-ready uploads belonging to a user. Anonymous profile
     * viewers only see accepted images rated safe or questionable.
     *
     * @return list<array{id: int, thumbSrc: ?string, status: string, uploadDate: string}>
     */
    public function getRecentUploadsForUser(
        int  $userId,
        int  $limit,
        bool $includePendingReview = true,
        ?int $viewerId = null,
    ): array
    {
        $uploads = [];
        foreach ($this->imageEntityService->findRecentByUser(
            $userId,
            $limit,
            $includePendingReview
                ? [ImageStatus::PENDING_REVIEW, ImageStatus::ACCEPTED]
                : [ImageStatus::ACCEPTED],
            $viewerId === null ? ImageAccessPolicy::anonymousVisibleRatings() : null,
        ) as $entity) {
            $uploads[] = [
                'id' => $entity->getId(),
                'thumbSrc' => $this->getThumbSrc($entity),
                'status' => $entity->getStatus()->value,
                'uploadDate' => $entity->getUploadDate()->format(DateTimeFormat::SQL),
            ];
        }
        return $uploads;
    }

    /**
     * Nearest detail-visible neighbor image id (next or previous by id), or
     * null when no accessible image exists in that direction. Inaccessible
     * images (e.g. other users' unapproved uploads) are skipped.
     */
    public function getNeighborId(int $id, bool $next, ?int $viewerId, bool $canAccessAll): ?int
    {
        return $next
            ? $this->imageEntityService->findNextAccessibleId($id, $viewerId, $canAccessAll)
            : $this->imageEntityService->findPreviousAccessibleId($id, $viewerId, $canAccessAll);
    }

    /**
     * Full detail data for a single image, or null for an unknown id.
     *
     * @return array<string, int|string|null|list<string>>|null
     */
    public function getImageDetail(int $id): ?array
    {
        $entity = $this->imageEntityService->findOneById($id);
        return $entity === null ? null : $this->getImageDetailForEntity($entity);
    }

    /**
     * Full detail data for an already loaded entity, avoiding a second image
     * lookup when the caller has applied the access policy to it.
     *
     * @return array<string, int|string|null|list<string>>
     */
    public function getImageDetailForEntity(ImageEntity $entity): array
    {
        $uploader = $this->userService->findOneById($entity->getUserId());
        $imageId = $entity->getId();
        return [
            'status' => $entity->getStatus()->value,
            'rating' => $entity->getRating()?->value,
            'id' => $entity->getId(),
            'uploadDate' => $entity->getUploadDate()->format(DateTimeFormat::SQL),
            'uploaderId' => $uploader?->getId(),
            'uploader' => $uploader?->getDisplayName(),
            'width' => $entity->getWidth(),
            'height' => $entity->getHeight(),
            'format' => $entity->getFormat(),
            'fileSize' => $entity->getFileSize(),
            'sampleSrc' => $this->getSampleSrc($entity),
            'downloadSrc' => $this->getDownloadSrc($entity),
            'tags' => $imageId === null ? [] : $this->tagAssociationService->getTagsForImage($imageId),
        ];
    }

    /**
     * The minimal tagme-game representation for a foreign pending-review image.
     * It contains only the id and the sample/download/tag data needed by the game;
     * regular detail metadata remains restricted to the owner and moderators.
     *
     * @return array{id: int|null, rating: ?string, sampleSrc: ?string, downloadSrc: ?string, tags: list<string>}
     */
    public function getTagmeGameForEntity(ImageEntity $entity): array
    {
        $imageId = $entity->getId();
        return [
            'id' => $imageId,
            'rating' => $entity->getRating()?->value,
            'sampleSrc' => $this->getSampleSrc($entity),
            'downloadSrc' => $this->getDownloadSrc($entity),
            'tags' => $imageId === null ? [] : $this->tagAssociationService->getTagsForImage($imageId),
        ];
    }

    /** @param list<string> $tagNames @return list<string> */
    private static function deduplicateTagNames(array $tagNames): array
    {
        $unique = [];
        foreach ($tagNames as $tagName) {
            if (!is_string($tagName)) {
                continue;
            }
            $tagName = TagName::normalize($tagName);
            if ($tagName === '') {
                continue;
            }
            $unique[$tagName] ??= $tagName;
        }
        return array_values($unique);
    }

    /**
     * Public static URL of a processed AVIF thumbnail, or null while unprocessed.
     * Thumbnails are intentionally public content-addressed files; Nginx serves
     * only the sharded AVIF path below the thumbnail directory.
     */
    public function getThumbSrc(ImageEntity $entity): ?string
    {
        $thumbFilename = $entity->getThumbFilename();
        if ($thumbFilename === null
            || !str_ends_with($thumbFilename, '.' . ImageType::AVIF->getFileExtension())
        ) {
            return null;
        }
        try {
            $relativePath = ImagePathLayout::relativePathForFileName($thumbFilename);
        } catch (InvalidArgumentException) {
            // A malformed stored filename cannot be turned into a safe URL.
            return null;
        }
        return self::THUMBNAIL_URL_PREFIX . $relativePath;
    }

    /**
     * URL of the protected viewing image endpoint, or null while the image has not
     * been processed yet. The endpoint itself enforces authentication and status.
     */
    public function getSampleSrc(ImageEntity $entity): ?string
    {
        if ($entity->getSampleFilename() === null) {
            return null;
        }
        return RouteEnum::API_IMAGE_SAMPLE->path() . '?name=' . rawurlencode($entity->getSampleFilename());
    }

    /**
     * URL of the protected download endpoint, or null while the image has not been
     * processed yet. The endpoint itself enforces authentication and status.
     */
    public function getDownloadSrc(ImageEntity $entity): ?string
    {
        if ($entity->getDownloadFilename() === null) {
            return null;
        }
        return RouteEnum::API_IMAGE_DOWNLOAD->path() . '?name=' . rawurlencode($entity->getDownloadFilename());
    }
}

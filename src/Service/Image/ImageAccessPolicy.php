<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Tag\TagAssociationService;

/**
 * Central image authorization policy.
 *
 * Product rules:
 * - Accepted images are public for detail and viewing sample when their
 *   rating is safe or questionable; unrated, nudity, and hardcore accepted
 *   images require authentication. Downloads still require an authenticated
 *   user, and authenticated users can see every rating.
 * - Uploaders and MOD+ can view and download their own pending-review images.
 * - Generated thumbnails are intentionally public static files and are not
 *   authorized by this policy.
 * - The tagme game may view the sample of a pending-review image tagged
 *   `tagme`, and authenticated users may download it, mutate its tags, and
 *   suggest tags for it. A non-tagme pending-review image stays invisible to
 *   everyone except its uploader and MOD+.
 * - Images queued for deletion are MOD+ only on every protected path.
 * - Unprocessed (`PENDING`) and rejected images are MOD+ only on every
 *   protected path; uploaders can inspect an image once it reaches the
 *   moderation queue.
 *
 * Every controller loads the image once and passes the entity to the named
 * method for its path instead of sharing one broad predicate, so the tagme
 * exemption cannot leak into an unrelated handler by accident and no handler
 * loads the same image twice for authorization and display.
 */
final readonly class ImageAccessPolicy
{
    private const string TAGME_TAG = 'tagme';

    /** Ratings anonymous visitors may see; every other rating (including null) is authenticated-only. */
    private const array ANONYMOUS_VISIBLE_RATINGS = [
        ImageRating::SAFE,
        ImageRating::QUESTIONABLE,
    ];

    public function __construct(
        private ImageEntityService $imageEntityService,
        private TagAssociationService $tagAssociationService,
        private ImageTagMutationPolicy $tagMutationPolicy,
    )
    {
    }

    /**
     * Ratings accepted in public list and profile queries for anonymous viewers.
     *
     * @return list<ImageRating>
     */
    public static function anonymousVisibleRatings(): array
    {
        return self::ANONYMOUS_VISIBLE_RATINGS;
    }

    /** Anonymous viewers see only safe and questionable images; authenticated viewers see every rating. */
    public static function canViewRating(?ImageRating $rating, ?int $userId): bool
    {
        return $userId !== null || in_array($rating, self::ANONYMOUS_VISIBLE_RATINGS, true);
    }

    public function findImage(int $id): ?ImageEntity
    {
        return $this->imageEntityService->findOneById($id);
    }

    /** Detail page (including neighbor navigation) visibility. */
    public function canViewDetail(ImageEntity $image, AccessLevel $accessLevel, ?int $userId = null): bool
    {
        if ($image->isDeleted()) {
            return $this->isModerator($accessLevel);
        }

        return match ($image->getStatus()) {
            ImageStatus::ACCEPTED => self::canViewRating($image->getRating(), $userId),
            ImageStatus::PENDING_REVIEW => $this->isModerator($accessLevel) || $this->isOwner($image, $userId),
            ImageStatus::PENDING, ImageStatus::REJECTED => $this->isModerator($accessLevel),
        };
    }

    /**
     * Viewing sample used by the image view and the tagme game. The name keeps
     * the tagme exemption explicit; it still covers public accepted images and
     * the uploader's own pending-review image.
     */
    public function canViewSampleForTagme(ImageEntity $image, AccessLevel $accessLevel, ?int $userId = null): bool
    {
        if ($image->isDeleted()) {
            return $this->isModerator($accessLevel);
        }

        return match ($image->getStatus()) {
            ImageStatus::ACCEPTED => self::canViewRating($image->getRating(), $userId),
            ImageStatus::PENDING_REVIEW => $this->canAccessPendingReview($image, $accessLevel, $userId, includeTagme: true),
            ImageStatus::PENDING, ImageStatus::REJECTED => $this->isModerator($accessLevel),
        };
    }

    /**
     * Download visibility. Downloads always require authentication, including
     * for accepted images; pending-review downloads are allowed for the
     * uploader, MOD+, and authenticated users when the image carries `tagme`
     * (the documented tagme-game policy).
     */
    public function canDownload(ImageEntity $image, AccessLevel $accessLevel, ?int $userId = null): bool
    {
        if ($userId === null) {
            return false;
        }
        if ($image->isDeleted()) {
            return $this->isModerator($accessLevel);
        }

        return match ($image->getStatus()) {
            ImageStatus::ACCEPTED => true,
            ImageStatus::PENDING_REVIEW => $this->canAccessPendingReview($image, $accessLevel, $userId, includeTagme: true),
            ImageStatus::PENDING, ImageStatus::REJECTED => $this->isModerator($accessLevel),
        };
    }

    /**
     * Resolves a content-addressed sample filename that may be referenced by
     * several image rows. Returns the first row visible to the viewer in the
     * caller-supplied order, or null when no referencing row is visible.
     *
     * @param list<ImageEntity> $images
     */
    public function findVisibleSampleForTagme(
        array $images,
        AccessLevel $accessLevel,
        ?int $userId = null,
    ): ?ImageEntity {
        foreach ($images as $image) {
            if ($this->canViewSampleForTagme($image, $accessLevel, $userId)) {
                return $image;
            }
        }
        return null;
    }

    /**
     * Resolves a content-addressed download filename that may be referenced by
     * several image rows. Returns the first row visible to the viewer in the
     * caller-supplied order, or null when no referencing row is visible.
     *
     * @param list<ImageEntity> $images
     */
    public function findVisibleDownload(
        array $images,
        AccessLevel $accessLevel,
        ?int $userId = null,
    ): ?ImageEntity {
        foreach ($images as $image) {
            if ($this->canDownload($image, $accessLevel, $userId)) {
                return $image;
            }
        }
        return null;
    }

    /** Add or remove tags directly on an image. */
    public function canMutateTags(ImageEntity $image, AccessLevel $accessLevel, ?int $userId = null): bool
    {
        return $this->canMutateImage($image, $accessLevel, $userId);
    }

    /** Change an image's content rating; uses the same mutation scope as tag changes. */
    public function canRate(ImageEntity $image, AccessLevel $accessLevel, ?int $userId = null): bool
    {
        return $this->canMutateImage($image, $accessLevel, $userId);
    }

    private function canMutateImage(ImageEntity $image, AccessLevel $accessLevel, ?int $userId = null): bool
    {
        return $this->tagMutationPolicy->canMutateTags(
            $image,
            $accessLevel,
            $userId,
            fn(): bool => $this->isTagmeTagged($image),
        );
    }

    /**
     * Suggest tags for the moderation queue. Suggestions require FELLOW or
     * higher; direct tagging stays open to every registered user (S28).
     */
    public function canSuggest(ImageEntity $image, AccessLevel $accessLevel, ?int $userId = null): bool
    {
        if ($userId === null || $accessLevel->value < AccessLevel::FELLOW->value) {
            return false;
        }
        if ($image->isDeleted()) {
            return $this->isModerator($accessLevel);
        }

        return match ($image->getStatus()) {
            ImageStatus::ACCEPTED => true,
            ImageStatus::PENDING_REVIEW => $this->canAccessPendingReview($image, $accessLevel, $userId, includeTagme: true),
            ImageStatus::PENDING, ImageStatus::REJECTED => $this->isModerator($accessLevel),
        };
    }

    /** Whether the viewer may list every pending-review image, not only their own. */
    public function canViewAllPending(AccessLevel $accessLevel): bool
    {
        return $this->isModerator($accessLevel);
    }

    private function canAccessPendingReview(
        ImageEntity $image,
        AccessLevel $accessLevel,
        ?int $userId,
        bool $includeTagme,
    ): bool {
        if ($userId === null) {
            return false;
        }
        if ($this->isModerator($accessLevel) || $this->isOwner($image, $userId)) {
            return true;
        }
        return $includeTagme && $this->isTagmeTagged($image);
    }

    private function isOwner(ImageEntity $image, ?int $userId): bool
    {
        return $userId !== null && $image->getUserId() === $userId;
    }

    private function isModerator(AccessLevel $accessLevel): bool
    {
        return $accessLevel->value >= AccessLevel::MOD->value;
    }

    private function isTagmeTagged(ImageEntity $image): bool
    {
        $imageId = $image->getId();
        if ($imageId === null) {
            return false;
        }
        return in_array(self::TAGME_TAG, $this->tagAssociationService->getTagsForImage($imageId), true);
    }
}

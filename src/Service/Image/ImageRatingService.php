<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Exception\ImageRatingMutationForbiddenException;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;

/**
 * Changes an image's content rating and records the audit entry in the same
 * transaction as the row update. The actor's mutation permission is rechecked
 * inside the transaction so a stale request cannot outlive a role, tagme, or
 * lifecycle change.
 */
readonly class ImageRatingService
{
    public function __construct(
        private ImageEntityService $imageEntityService,
        private UserService        $userService,
        private AuditLogService    $auditLogService,
        private ImageAccessPolicy  $imageAccessPolicy,
    )
    {
    }

    /**
     * Returns the current image, or null for an unknown id. An unchanged rating
     * is a no-op success without an audit entry.
     *
     * @throws ImageRatingMutationForbiddenException When the actor may no longer mutate the image.
     */
    public function updateRating(int $imageId, ImageRating $rating, int $actorId): ?ImageEntity
    {
        if ($imageId < 1) {
            return null;
        }

        return $this->imageEntityService->runInTransaction(function () use ($imageId, $rating, $actorId): ?ImageEntity {
            $image = $this->imageEntityService->findOneById($imageId);
            if ($image === null) {
                return null;
            }

            $actor = $this->userService->findOneById($actorId);
            if ($actor === null
                || !$this->imageAccessPolicy->canRate($image, $actor->getAccessLevel(), $actorId)) {
                throw new ImageRatingMutationForbiddenException();
            }

            $previousRating = $image->getRating();
            if ($previousRating === $rating) {
                return $image;
            }

            $image->setRating($rating);
            $this->imageEntityService->update($image);
            $this->auditLogService->record(
                $actorId,
                AuditActionType::IMAGE_RATING_CHANGED,
                sprintf(
                    'image_id=%d;rating=%s->%s',
                    $imageId,
                    $previousRating?->value ?? 'null',
                    $rating->value,
                ),
            );
            return $image;
        });
    }
}

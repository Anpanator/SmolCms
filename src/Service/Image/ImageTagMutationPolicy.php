<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use Closure;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\ImageEntity;

/**
 * The tag-mutation rule shared by request authorization and transactional writes.
 *
 * The tag lookup is lazy: owner, moderator, accepted-image, and other
 * non-pending-review decisions must not require an association query.
 */
final readonly class ImageTagMutationPolicy
{
    public function canMutateTags(
        ImageEntity $image,
        AccessLevel $accessLevel,
        ?int $userId,
        Closure $tagmeLookup,
    ): bool {
        if ($userId === null) {
            return false;
        }
        if ($image->isDeleted()) {
            return $this->isModerator($accessLevel);
        }

        return match ($image->getStatus()) {
            ImageStatus::ACCEPTED => true,
            ImageStatus::PENDING_REVIEW => $this->canAccessPendingReview(
                $image,
                $accessLevel,
                $userId,
                $tagmeLookup,
            ),
            ImageStatus::PENDING, ImageStatus::REJECTED => $this->isModerator($accessLevel),
        };
    }

    private function canAccessPendingReview(
        ImageEntity $image,
        AccessLevel $accessLevel,
        int $userId,
        Closure $tagmeLookup,
    ): bool {
        if ($this->isModerator($accessLevel) || $this->isOwner($image, $userId)) {
            return true;
        }
        return $tagmeLookup();
    }

    private function isOwner(ImageEntity $image, int $userId): bool
    {
        return $image->getUserId() === $userId;
    }

    private function isModerator(AccessLevel $accessLevel): bool
    {
        return $accessLevel->value >= AccessLevel::MOD->value;
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Authorization\ResourcePolicy;

/**
 * Resource-policy adapter for image detail and neighbor navigation.
 *
 * The image access policy decides visibility for authenticated users,
 * uploaders, moderators, and anonymous visitors (accepted images stay public).
 * Unknown ids are left to the handler so it can keep answering 404 instead of
 * turning a missing resource into 403.
 */
final readonly class ImageDetailResourcePolicy implements ResourcePolicy
{
    public function __construct(
        private ImageAccessPolicy $imageAccessPolicy,
    )
    {
    }

    public function canAccess(int $resourceId, ?SessionUserData $user, Request $request): bool
    {
        $image = $this->imageAccessPolicy->findImage($resourceId);
        if ($image === null) {
            return true;
        }

        return $this->imageAccessPolicy->canViewDetail(
            $image,
            $user?->accessLevel ?? AccessLevel::NOVICE,
            $user?->id,
        );
    }
}

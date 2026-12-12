<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\UserService;

/**
 * Completeness and post-processing status rules shared by the worker pipeline.
 * The uploader's access level is looked up at save time so a role change during
 * encoding is respected.
 */
readonly class ImageProcessingPolicy
{
    public function __construct(
        private UserService $userService,
        private LoggingService $loggingService,
    ) {
    }

    public function isFullyProcessed(ImageEntity $entity): bool
    {
        return $entity->getStatus() !== ImageStatus::PENDING
            && $entity->getThumbFilename() !== null
            && $entity->getSampleFilename() !== null
            && $entity->getDownloadFilename() !== null
            && $entity->getWidth() !== null
            && $entity->getHeight() !== null
            && $entity->getFormat() !== null
            && $entity->getFileSize() !== null;
    }

    public function resolvePostProcessingStatus(ImageEntity $entity): ImageStatus
    {
        $uploader = $this->userService->findOneById($entity->getUserId());
        if ($uploader === null) {
            $this->loggingService->log(
                LogLevel::ERROR,
                "Uploader of image {$entity->getId()} no longer exists; keeping it in the review queue."
            );
            return ImageStatus::PENDING_REVIEW;
        }
        return $uploader->getAccessLevel()->value >= AccessLevel::WIZARD->value
            ? ImageStatus::ACCEPTED
            : ImageStatus::PENDING_REVIEW;
    }
}

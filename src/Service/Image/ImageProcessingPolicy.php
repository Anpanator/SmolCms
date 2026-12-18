<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use DateTime;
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
    public const int MAX_PROCESSING_ATTEMPTS = 3;
    public const int MAX_RETRY_DELAY_SECONDS = 60;
    private const int BASE_RETRY_DELAY_SECONDS = 1;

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

    /** Whether a row may be selected for another processing attempt. */
    public function isRetryEligible(ImageEntity $entity, ?DateTime $now = null): bool
    {
        if ($entity->getProcessingQuarantinedAt() !== null
            || $entity->getProcessingAttempts() >= self::MAX_PROCESSING_ATTEMPTS
        ) {
            return false;
        }
        $nextAttempt = $entity->getProcessingNextAttemptAt();
        return $nextAttempt === null || $nextAttempt <= ($now ?? new DateTime());
    }

    /** Records one failed attempt and either backs off or quarantines the row. */
    public function applyProcessingFailure(ImageEntity $entity, DateTime $now): void
    {
        if ($entity->getProcessingQuarantinedAt() !== null) {
            return;
        }

        $attempts = $entity->getProcessingAttempts() + 1;
        $entity->setProcessingAttempts($attempts);
        if ($attempts >= self::MAX_PROCESSING_ATTEMPTS) {
            $entity->setProcessingNextAttemptAt(null);
            $entity->setProcessingQuarantinedAt(clone $now);
            return;
        }

        $delay = min(
            self::MAX_RETRY_DELAY_SECONDS,
            self::BASE_RETRY_DELAY_SECONDS * (2 ** ($attempts - 1)),
        );
        $nextAttempt = clone $now;
        $nextAttempt->modify("+{$delay} seconds");
        $entity->setProcessingNextAttemptAt($nextAttempt);
        $entity->setProcessingQuarantinedAt(null);
    }

    /** Clears retry state after a successful variant commit. */
    public function clearProcessingFailure(ImageEntity $entity): void
    {
        $entity->setProcessingAttempts(0);
        $entity->setProcessingNextAttemptAt(null);
        $entity->setProcessingQuarantinedAt(null);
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

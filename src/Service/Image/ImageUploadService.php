<?php
declare(strict_types=1);

namespace SmolCms\Service\Image;

use DateTime;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Exception\DuplicateImageException;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Tag\TagService;
use Throwable;

/**
 * Orchestrates a single synchronous image upload: validate the image, store the
 * original bytes under IMAGE_STORAGE_DIR and create its pending database record.
 * The actor id is supplied by the caller; the audit entry is written inside the
 * same transaction as the image and tag association.
 */
readonly class ImageUploadService
{
    public function __construct(
        private ImageProcessorFacade $imageProcessorFacade,
        private ImageStorageService  $imageStorageService,
        private ImageEntityService   $imageEntityService,
        private TagService           $tagService,
        private AuditLogService      $auditLogService,
        private ContextService       $contextService,
        private LoggingService       $loggingService,
    )
    {
    }

    /**
     * Whether an image with the same original-byte checksum already exists.
     * Duplicate uploads are rejected before any bytes or records are stored.
     */
    public function hasDuplicateChecksum(string $checksum): bool
    {
        return $this->imageEntityService->findOneByChecksum($checksum) !== null;
    }

    public function upload(string $imageData, ImageType $imageType, int $userId): ImageEntity
    {
        if ($userId < 1) {
            throw new InvalidStateException('Cannot upload an image without an authenticated user.');
        }

        $checksum = hash('sha256', $imageData);
        if ($this->hasDuplicateChecksum($checksum)) {
            throw new DuplicateImageException('An image with this checksum has already been uploaded.');
        }

        $image = $this->imageProcessorFacade->sanitizeImage($imageData, $imageType);
        $originalWriteAttempted = false;

        try {
            // Row insertion, original write and audit entry share this immediate
            // transaction; post-commit cleanup relies on that ordering.
            return $this->imageEntityService->runInTransaction(function () use (
                $imageData,
                $imageType,
                $image,
                $checksum,
                $userId,
                &$originalWriteAttempted,
            ): ImageEntity {
                $entity = new ImageEntity(
                    id: null,
                    userId: $userId,
                    uploadDate: new DateTime(),
                    status: ImageStatus::PENDING,
                    checksum: $checksum,
                    originalExtension: $imageType->getFileExtension(),
                    thumbFilename: null,
                    sampleFilename: null,
                    downloadFilename: null,
                    width: imagesx($image),
                    height: imagesy($image),
                    format: $imageType->getFileExtension(),
                    fileSize: strlen($imageData),
                );
                $this->imageEntityService->saveAsNew($entity);
                if ($entity->getId() === null) {
                    throw new InvalidStateException('The uploaded image was saved without an ID.');
                }
                $originalWriteAttempted = true;
                $this->imageStorageService->storeOriginal($imageData, $imageType, $image);
                $this->tagService->attachTagToImage($entity->getId(), 'tagme');
                $context = 'image_id=' . $entity->getId();
                if ($this->contextService->getContext(ContextKey::AUTHENTICATED_VIA_API) === true) {
                    $context .= ';via=api';
                }
                $this->auditLogService->record($userId, AuditActionType::IMAGE_UPLOADED, $context);

                return $entity;
            });
        } catch (Throwable $exception) {
            if ($originalWriteAttempted) {
                $this->deleteUnreferencedOriginal($checksum, $imageType);
            }
            throw $exception;
        }
    }

    /**
     * Removes the original written by a failed upload unless another committed
     * row now references it.
     *
     * The reference check and the unlink run inside one BEGIN IMMEDIATE
     * transaction, the same write lock used by the upload path (row insert, file
     * write, audit, commit). The two operations therefore serialize:
     * - if the concurrent upload committed first, the recheck sees its row and
     *   skips the unlink;
     * - if this cleanup acquires the lock first, it unlinks and the waiting
     *   upload then inserts its row and writes the file again.
     * A bare check followed by an unlink outside a transaction lets a concurrent
     * upload commit between the two steps, after which cleanup deletes the valid
     * upload's original.
     *
     * This method never throws: it runs while propagating the original upload
     * failure, so a cleanup lock or filesystem error must not mask that failure.
     * If an outer transaction is still open, the failed row is not rolled back
     * yet and unlinking would be premature; skip and log instead.
     */
    private function deleteUnreferencedOriginal(string $checksum, ImageType $imageType): void
    {
        if ($this->imageEntityService->isInTransaction()) {
            $this->loggingService->log(
                LogLevel::WARNING,
                'Skipped failed-upload original cleanup because an outer transaction is open.',
            );
            return;
        }

        try {
            $this->imageEntityService->runInTransaction(function () use ($checksum, $imageType): void {
                if ($this->imageEntityService->findByOriginalChecksum(
                    $checksum,
                    $imageType->getFileExtension(),
                ) !== []) {
                    return;
                }
                $this->imageStorageService->deleteOriginal($checksum, $imageType);
            });
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                sprintf(
                    'Could not remove original image "%s" after a failed upload: %s',
                    $checksum . '.' . $imageType->getFileExtension(),
                    $throwable->getMessage(),
                ),
            );
        }
    }
}

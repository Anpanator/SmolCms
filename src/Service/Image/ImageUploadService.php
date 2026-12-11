<?php
declare(strict_types=1);

namespace SmolCms\Service\Image;

use DateTime;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Upload\ImageUploadFailure;
use SmolCms\Data\Upload\ImageUploadResult;
use SmolCms\Data\Upload\UploadedFile;
use SmolCms\Exception\DuplicateImageException;
use SmolCms\Exception\FileAccessException;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Validation\ImageUploadValidator;
use Throwable;

/**
 * Orchestrates synchronous image uploads: read the uploaded bytes, hash and
 * type-detect them once, enforce the duplicate policy and request byte budget,
 * store the original under IMAGE_STORAGE_DIR and create the pending database
 * record. The actor id is supplied by the caller; the audit entry is written
 * inside the same transaction as the image and tag association.
 *
 * HTTP controllers only map request files into UploadedFile values and map the
 * returned ImageUploadResult to a response. CLI and worker callers use the same
 * entry points directly.
 */
readonly class ImageUploadService
{
    public function __construct(
        private ImageProcessorFacade     $imageProcessorFacade,
        private ImageStorageService      $imageStorageService,
        private ImageEntityService       $imageEntityService,
        private TagService               $tagService,
        private AuditLogService          $auditLogService,
        private ContextService           $contextService,
        private LoggingService           $loggingService,
        private ImageUploadValidator     $imageUploadValidator,
        private ImageTypeDetectionFacade $imageTypeDetectionFacade,
        private FileSystemAccessService  $fileSystemAccessService,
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
        $this->assertUserId($userId);
        $checksum = hash('sha256', $imageData);

        return $this->storeImage($imageData, $imageType, $userId, $checksum);
    }

    /**
     * Validates and stores one multipart batch. Every file is read, hashed,
     * type-detected, duplicate-checked and counted against the request byte
     * budget before the first image is stored, so a rejected batch leaves no
     * rows, files, or audit entries behind. Storage failures propagate as
     * exceptions; only expected validation outcomes are returned as failures.
     *
     * @param list<UploadedFile> $files
     */
    public function uploadBatch(array $files, int $userId): ImageUploadResult
    {
        $this->assertUserId($userId);

        $status = $this->imageUploadValidator->getStatusForFiles($files);
        if ($status !== HttpStatus::OK) {
            return ImageUploadResult::failed(match ($status) {
                HttpStatus::PAYLOAD_TOO_LARGE => ImageUploadFailure::TOO_LARGE,
                HttpStatus::INTERNAL_SERVER_ERROR => ImageUploadFailure::UNREADABLE,
                default => ImageUploadFailure::INVALID_FILE,
            });
        }

        /** @var list<array{content: string, checksum: string, imageType: ImageType}> $prepared */
        $prepared = [];
        $checksums = [];
        $totalBytes = 0;
        $maxTotalBytes = $this->imageUploadValidator->getMaxTotalBytes();

        foreach ($files as $file) {
            try {
                $content = $this->fileSystemAccessService->readFile($file->tempPath);
            } catch (FileAccessException) {
                return ImageUploadResult::failed(ImageUploadFailure::UNREADABLE);
            }

            // Hash the bytes once from the single read. The checksum flows into
            // storage below, so the upload does not read, hash, or decode the
            // content a second time. SMC-37 may reduce duplicate detection cost
            // further without changing this contract.
            $checksum = hash('sha256', $content);
            if (isset($checksums[$checksum]) || $this->hasDuplicateChecksum($checksum)) {
                return ImageUploadResult::failed(ImageUploadFailure::DUPLICATE);
            }
            $checksums[$checksum] = true;

            $totalBytes += strlen($content);
            if ($totalBytes > $maxTotalBytes) {
                return ImageUploadResult::failed(ImageUploadFailure::TOO_LARGE);
            }

            $imageType = $this->imageTypeDetectionFacade->getImageType($content);
            if ($imageType === null) {
                return ImageUploadResult::failed(ImageUploadFailure::INVALID_FILE);
            }

            $prepared[] = [
                'content' => $content,
                'checksum' => $checksum,
                'imageType' => $imageType,
            ];
        }

        $images = [];
        foreach ($prepared as $upload) {
            $images[] = $this->storeImage(
                $upload['content'],
                $upload['imageType'],
                $userId,
                $upload['checksum'],
            );
        }

        return ImageUploadResult::uploaded($images);
    }

    private function assertUserId(int $userId): void
    {
        if ($userId < 1) {
            throw new InvalidStateException('Cannot upload an image without an authenticated user.');
        }
    }

    /**
     * Stores one already validated and hashed image. A final checksum lookup
     * keeps the duplicate rejection race-safe, and the checksum is reused for
     * storage so the bytes are not hashed again.
     */
    private function storeImage(
        string    $imageData,
        ImageType $imageType,
        int       $userId,
        string    $checksum,
    ): ImageEntity {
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
                $this->imageStorageService->storeOriginal($imageData, $imageType, $image, $checksum);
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

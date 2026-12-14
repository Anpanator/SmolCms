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
use SmolCms\Data\Upload\PreparedImage;
use SmolCms\Data\Upload\UploadedFile;
use SmolCms\Exception\DuplicateImageException;
use SmolCms\Exception\FileAccessException;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Validation\ImageUploadValidator;
use Throwable;

/**
 * Orchestrates synchronous image uploads in one pass: read each uploaded file
 * once, hash it once, detect its type once, decode it once to capture
 * dimensions, then store the original bytes and create the pending record.
 * The checksum, type, and dimensions flow into storage so nothing is read,
 * hashed, or decoded a second time. The actor id is supplied by the caller; the
 * audit entry is written inside the same transaction as the image and tag
 * association.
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
        private TagAssociationService    $tagAssociationService,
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
        $this->assertNoDuplicateChecksums([$checksum]);

        return $this->storePreparedImages(
            [$this->prepareImage($imageData, $imageType, $checksum)],
            $userId,
            preflightDuplicates: false,
        )[0];
    }

    /**
     * Validates and stores one multipart batch. Every file is read, hashed,
     * type-detected and counted against the request byte budget before the
     * first image is decoded or stored, so a rejected batch leaves no rows,
     * files, or audit entries behind. Storage failures propagate as exceptions;
     * only expected validation outcomes are returned as failures.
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
            // content a second time.
            $checksum = hash('sha256', $content);
            if (isset($checksums[$checksum])) {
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

        // One lookup covers every checksum in the batch, before any image is
        // decoded or written. The store rechecks under the write lock below.
        if ($this->imageEntityService->findExistingChecksums(array_keys($checksums)) !== []) {
            return ImageUploadResult::failed(ImageUploadFailure::DUPLICATE);
        }

        $images = [];
        $preparedImages = [];
        foreach ($prepared as $upload) {
            $preparedImages[] = $this->prepareImage(
                $upload['content'],
                $upload['imageType'],
                $upload['checksum'],
            );
        }
        try {
            $storedImages = $this->storePreparedImages($preparedImages, $userId, preflightDuplicates: false);
        } catch (DuplicateImageException) {
            return ImageUploadResult::failed(ImageUploadFailure::DUPLICATE);
        }
        foreach ($storedImages as $image) {
            $images[] = $image;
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
     * Decodes one already detected image once to verify it and capture its
     * dimensions, then frees the GD resource immediately. The returned value
     * carries the original bytes, checksum, type, and dimensions into storage.
     */
    private function prepareImage(string $content, ImageType $imageType, string $checksum): PreparedImage
    {
        $image = $this->imageProcessorFacade->sanitizeImage($content, $imageType);
        try {
            return new PreparedImage(
                content: $content,
                checksum: $checksum,
                imageType: $imageType,
                width: imagesx($image),
                height: imagesy($image),
            );
        } finally {
            // PHP 8 frees GD resources when the last reference goes away;
            // imagedestroy() is deprecated and a no-op.
            unset($image);
        }
    }

    /**
     * Stores the prepared images in one immediate transaction: duplicate
     * recheck, row inserts, original writes, tag associations, and audit entries
     * commit together. Original writes share the SQLite write lock with worker
     * and delete cleanup, so an in-flight upload cannot be treated as an orphan.
     * Any failure removes every original whose write was attempted by this call
     * after the rollback and reference recheck.
     *
     * @param list<PreparedImage> $uploads
     * @return list<ImageEntity>
     */
    private function storePreparedImages(
        array $uploads,
        int   $userId,
        bool  $preflightDuplicates = true,
    ): array {
        $checksums = array_map(
            static fn(PreparedImage $upload): string => $upload->checksum,
            $uploads,
        );
        if ($preflightDuplicates) {
            $this->assertNoDuplicateChecksums($checksums);
        }

        /** @var list<PreparedImage> $written */
        $written = [];
        try {
            return $this->imageEntityService->runInTransaction(function () use (
                $uploads,
                $userId,
                $checksums,
                &$written,
            ): array {
                // Recheck under the write lock: a concurrent upload may have
                // committed since the preflight.
                $this->assertNoDuplicateChecksums($checksums);

                $images = [];
                foreach ($uploads as $upload) {
                    $entity = new ImageEntity(
                        id: null,
                        userId: $userId,
                        uploadDate: new DateTime(),
                        status: ImageStatus::PENDING,
                        checksum: $upload->checksum,
                        originalExtension: $upload->imageType->getFileExtension(),
                        thumbFilename: null,
                        sampleFilename: null,
                        downloadFilename: null,
                        width: $upload->width,
                        height: $upload->height,
                        format: $upload->imageType->getFileExtension(),
                        fileSize: strlen($upload->content),
                    );
                    $this->imageEntityService->saveAsNew($entity);
                    $entityId = $entity->getId();
                    if ($entityId === null) {
                        throw new InvalidStateException('The uploaded image was saved without an ID.');
                    }
                    // Track the write attempt before touching the filesystem:
                    // storage may write the content-addressed file and then throw,
                    // and the catch below must still remove that original after
                    // the transaction rolls back.
                    $written[] = $upload;
                    $this->imageStorageService->storeOriginal(
                        $upload->content,
                        $upload->imageType,
                        $upload->width,
                        $upload->height,
                        $upload->checksum,
                    );
                    $this->tagAssociationService->attachTagToImage($entityId, 'tagme');
                    $context = 'image_id=' . $entityId;
                    if ($this->contextService->getContext(ContextKey::AUTHENTICATED_VIA_API) === true) {
                        $context .= ';via=api';
                    }
                    $this->auditLogService->record($userId, AuditActionType::IMAGE_UPLOADED, $context);
                    $images[] = $entity;
                }

                return $images;
            });
        } catch (Throwable $exception) {
            foreach ($written as $upload) {
                $this->deleteUnreferencedOriginal($upload->checksum, $upload->imageType);
            }
            throw $exception;
        }
    }

    /** @param list<string> $checksums */
    private function assertNoDuplicateChecksums(array $checksums): void
    {
        if ($this->imageEntityService->findExistingChecksums($checksums) === []) {
            return;
        }
        throw new DuplicateImageException('An image with this checksum has already been uploaded.');
    }

    /**
     * Removes the original written by a failed upload unless another committed
     * row now references it.
     *
     * The reference check and the unlink run inside one BEGIN IMMEDIATE
     * transaction, the same write lock used by the upload path (duplicate
     * recheck, row insert, audit, commit). The two operations therefore
     * serialize:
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

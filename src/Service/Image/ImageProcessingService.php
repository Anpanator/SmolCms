<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use ErrorException;
use GdImage;
use InvalidArgumentException;
use RuntimeException;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\File\FileSystemAccessService;
use Throwable;

/**
 * Batch processor for originals in the flat upload directory. The database selects
 * the next pending or partially written rows, oldest first, so input work is bounded
 * by the batch rather than by the backlog. Each row's checksum and extension locate
 * its original file, and newer active rows for the same original are discarded as
 * duplicates before processing; partial rows are regenerated from scratch. If every
 * matching row is complete, the leftover original is warned about and deleted
 * without re-encoding it. Variant files are content-addressed, so a retry overwrites
 * the same paths safely.
 *
 * When no processable rows remain, one bounded pass cleans up completed and orphaned
 * originals. A failure on one original is logged and left in the upload directory for
 * retry; the rest of the batch is still processed.
 */
class ImageProcessingService
{
    private const int THUMB_MAX_SIZE = 512;
    private const int SAMPLE_MAX_SIZE = 2048;
    private const int DOWNLOAD_MAX_SIZE = 16384;
    private const int VARIANT_QUALITY = 66;

    public function __construct(
        private ImageEntityService $imageEntityService,
        private UserService $userService,
        private ImageStorageService $thumbStorage,
        private ImageStorageService $sampleStorage,
        private ImageStorageService $downloadStorage,
        private string $originalStoragePath,
        private LoggingService $loggingService,
        private FileSystemAccessService $fileSystemAccessService,
    ) {
    }

    /**
     * Processes up to $batchSize incomplete image records (oldest uploads first).
     *
     * @return int The number of image records successfully processed.
     */
    public function processBatch(int $batchSize): int
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be a positive integer.');
        }

        $candidates = $this->findOriginalCandidates($batchSize);
        $processed = 0;
        foreach ($candidates as $candidate) {
            try {
                $processed += $this->processOriginal($candidate, max(0, $batchSize - $processed));
            } catch (Throwable $t) {
                $this->loggingService->log(
                    LogLevel::ERROR,
                    "Failed to process original {$candidate['fileName']}: {$t->getMessage()}"
                );
            }
        }

        if ($candidates === []) {
            $this->cleanupOriginals($batchSize);
        }
        return $processed;
    }

    /**
     * Builds candidates from the next processable database rows only. Grouping by
     * checksum keeps the number of follow-up queries bounded by the batch, even when
     * a backlog contains the same original many times.
     *
     * @return list<array{
     *     fileName: string,
     *     checksum: string,
     *     extension: string,
     *     entities: list<ImageEntity>,
     *     uploadDate: \DateTime
     * }>
     */
    private function findOriginalCandidates(int $batchSize): array
    {
        $processableEntities = $this->imageEntityService->findProcessableImages($batchSize);
        if ($processableEntities === []) {
            return [];
        }

        $groups = [];
        foreach ($processableEntities as $entity) {
            $key = $entity->getChecksum() . '.' . $entity->getOriginalExtension();
            $groups[$key] = [
                'checksum' => $entity->getChecksum(),
                'extension' => $entity->getOriginalExtension(),
            ];
        }

        $candidates = [];
        foreach ($groups as $group) {
            if (ImageType::tryFrom($group['extension']) === null) {
                continue;
            }

            // Re-read the full row set so duplicate reconciliation still sees rows that
            // are already complete or queued for deletion, not just the processable slice.
            $entities = $this->imageEntityService->findByOriginalChecksum(
                $group['checksum'],
                $group['extension'],
            );
            if ($entities === []) {
                continue;
            }

            usort($entities, static function (ImageEntity $left, ImageEntity $right): int {
                $dateOrder = $left->getUploadDate() <=> $right->getUploadDate();
                return $dateOrder !== 0 ? $dateOrder : ($left->getId() <=> $right->getId());
            });

            $candidates[] = [
                'fileName' => ImagePathLayout::fileName($group['checksum'], $group['extension']),
                'checksum' => $group['checksum'],
                'extension' => $group['extension'],
                'entities' => $entities,
                'uploadDate' => $entities[0]->getUploadDate(),
            ];
        }

        usort($candidates, static function (array $left, array $right): int {
            $dateOrder = $left['uploadDate'] <=> $right['uploadDate'];
            return $dateOrder !== 0 ? $dateOrder : strcmp($left['fileName'], $right['fileName']);
        });

        return $candidates;
    }

    /**
     * Bounded cleanup for originals that no processable row selects: completed rows
     * whose file deletion was interrupted, and files with no database row at all.
     * Keeps originals for queued, unprocessed rows so a restore can still process them.
     */
    private function cleanupOriginals(int $batchSize): void
    {
        $examinedFiles = 0;
        foreach ($this->fileSystemAccessService->listFiles($this->originalStoragePath) as $fileName) {
            if ($examinedFiles >= $batchSize) {
                return;
            }
            $parsed = $this->parseOriginalFileName($fileName);
            if ($parsed === null) {
                continue;
            }
            $examinedFiles++;

            $entities = $this->imageEntityService->findByOriginalChecksum(
                $parsed['checksum'],
                $parsed['extension'],
            );
            if ($entities === []) {
                $this->loggingService->log(
                    LogLevel::WARNING,
                    "Original $fileName has no matching database image; deleting the orphaned original."
                );
                $this->deleteOriginalFile($fileName);
                continue;
            }

            foreach ($entities as $entity) {
                if (!$entity->isDeleted() && !$this->isFullyProcessed($entity)) {
                    // A row created after the scheduler query; the next run processes it.
                    continue 2;
                }
            }
            if (!$this->areAllFullyProcessed($entities)) {
                // Queued, unprocessed rows keep their original in case they are restored.
                continue;
            }

            $this->loggingService->log(
                LogLevel::WARNING,
                "Original $fileName is already fully processed; skipping processing and deleting it."
            );
            $this->deleteOriginalFile($fileName);
        }
    }

    /** @param list<ImageEntity> $entities */
    private function areAllFullyProcessed(array $entities): bool
    {
        foreach ($entities as $entity) {
            if (!$this->isFullyProcessed($entity)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return array{checksum: string, extension: string}|null
     */
    private function parseOriginalFileName(string $fileName): ?array
    {
        if (preg_match('/\A([0-9a-f]{64})\.([a-z]+)\z/', $fileName, $matches) !== 1) {
            return null;
        }
        if (ImageType::tryFrom($matches[2]) === null) {
            return null;
        }
        return ['checksum' => $matches[1], 'extension' => $matches[2]];
    }

    /**
     * @param array{
     *     fileName: string,
     *     checksum: string,
     *     extension: string,
     *     entities: list<ImageEntity>,
     *     uploadDate: \DateTime
     * } $candidate
     */
    private function processOriginal(array $candidate, int $remainingBatchSize): int
    {
        if ($candidate['entities'] === []) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Original {$candidate['fileName']} has no matching database image; deleting the orphaned original."
            );
            $this->deleteOriginalFile($candidate['fileName']);
            return 0;
        }

        $entities = $this->discardDuplicateEntities($candidate['entities'], $candidate['fileName']);

        $partialEntities = array_values(array_filter(
            $entities,
            fn(ImageEntity $entity): bool => !$this->isFullyProcessed($entity),
        ));

        if ($partialEntities === []) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Original {$candidate['fileName']} is already fully processed; skipping processing and deleting it."
            );
            $this->deleteOriginalFile($candidate['fileName']);
            return 0;
        }

        $entitiesToProcess = array_values(array_filter(
            $partialEntities,
            static fn(ImageEntity $entity): bool => !$entity->isDeleted(),
        ));
        if ($entitiesToProcess === []) {
            // Keep originals for queued, unprocessed records in case they are restored.
            return 0;
        }
        if ($remainingBatchSize === 0) {
            return 0;
        }
        $entitiesToProcess = array_slice($entitiesToProcess, 0, $remainingBatchSize);

        // The file name is the stored checksum plus extension, so the association is
        // verified without reading and hashing the whole original up front. The bytes
        // are read once, only when variants actually need to be generated.
        if ($candidate['fileName'] !== ImagePathLayout::fileName($candidate['checksum'], $candidate['extension'])) {
            throw new RuntimeException("Original {$candidate['fileName']} does not match its stored checksum.");
        }

        $originalPath = $this->originalStoragePath . '/' . $candidate['fileName'];
        $originalContent = $this->fileSystemAccessService->readFile($originalPath);
        $variants = $this->createVariants($originalContent, $entitiesToProcess[0]);
        $processed = 0;
        $saveFailed = false;
        foreach ($entitiesToProcess as $entity) {
            try {
                $entity->setThumbFilename($variants['thumbFilename']);
                $entity->setSampleFilename($variants['sampleFilename']);
                $entity->setDownloadFilename($variants['downloadFilename']);
                $entity->setWidth($variants['width']);
                $entity->setHeight($variants['height']);
                $entity->setFormat($variants['format']);
                $entity->setFileSize($variants['fileSize']);
                if ($entity->getStatus() === ImageStatus::PENDING) {
                    $entity->setStatus($this->resolvePostProcessingStatus($entity));
                }
                $this->imageEntityService->saveOrUpdate($entity);
                $processed++;
            } catch (Throwable $t) {
                $saveFailed = true;
                $this->loggingService->log(
                    LogLevel::ERROR,
                    "Failed to process image {$entity->getId()}: {$t->getMessage()}"
                );
            }
        }
        if ($saveFailed) {
            return $processed;
        }

        foreach ($entities as $entity) {
            if (!$this->isFullyProcessed($entity)) {
                return $processed;
            }
        }

        $this->deleteOriginalFile($candidate['fileName']);
        return $processed;
    }

    /**
     * Keeps the oldest active record for an original and permanently removes newer
     * active duplicates that bypassed the upload-time checksum check. Queued records
     * are left untouched so they can still be restored.
     *
     * @param list<ImageEntity> $entities Sorted oldest first.
     * @return list<ImageEntity>
     */
    private function discardDuplicateEntities(array $entities, string $fileName): array
    {
        $activeEntities = array_values(array_filter(
            $entities,
            static fn(ImageEntity $entity): bool => !$entity->isDeleted(),
        ));
        if (count($activeEntities) <= 1) {
            return $entities;
        }

        $canonical = $activeEntities[0];
        $discardedIds = [];
        foreach (array_slice($activeEntities, 1) as $duplicate) {
            $duplicateId = $duplicate->getId();
            if ($duplicateId === null) {
                continue;
            }
            $this->imageEntityService->deleteById($duplicateId);
            $discardedIds[] = $duplicateId;
        }
        if ($discardedIds === []) {
            return $entities;
        }

        $discardedLookup = array_fill_keys($discardedIds, true);
        $this->loggingService->log(
            LogLevel::WARNING,
            sprintf(
                'Original %s has duplicate image records; keeping image %d and discarding image(s) %s.',
                $fileName,
                $canonical->getId(),
                implode(', ', $discardedIds),
            )
        );

        return array_values(array_filter(
            $entities,
            static fn(ImageEntity $entity): bool => !isset($discardedLookup[$entity->getId()]),
        ));
    }

    private function isFullyProcessed(ImageEntity $entity): bool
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

    /**
     * Rebuilds and stores every variant from source pixels. Existing content-addressed
     * files are overwritten, which makes recovery from a partial row deterministic.
     *
     * @return array{
     *     thumbFilename: string,
     *     sampleFilename: string,
     *     downloadFilename: string,
     *     width: int,
     *     height: int,
     *     format: string,
     *     fileSize: int
     * }
     */
    private function createVariants(string $originalContent, ImageEntity $entity): array
    {
        $image = $this->decodeOriginal($originalContent, $entity);
        $originalType = ImageType::from($entity->getOriginalExtension());

        $thumbImage = ImageResizer::resizeToFit($image, self::THUMB_MAX_SIZE, self::THUMB_MAX_SIZE);
        $thumbContent = $this->encode($thumbImage, ImageType::AVIF, self::VARIANT_QUALITY);

        $sampleImage = ImageResizer::resizeToFit($image, self::SAMPLE_MAX_SIZE, self::SAMPLE_MAX_SIZE);
        $sampleContent = $this->encode($sampleImage, ImageType::WEBP, self::VARIANT_QUALITY);

        $downloadImage = ImageResizer::resizeToFit($image, self::DOWNLOAD_MAX_SIZE, self::DOWNLOAD_MAX_SIZE);
        [$downloadContent, $downloadType] = $this->buildDownloadContent($downloadImage, $originalType);

        // The frontend metadata sidebar shows the download image's dimensions, format and
        // file size, so the entity metadata mirrors the download variant.
        $downloadChecksum = hash('sha256', $downloadContent);
        $downloadExtension = $downloadType->getFileExtension();

        $thumbFilename = $this->storeVariant($this->thumbStorage, $thumbContent, ImageType::AVIF);
        $sampleFilename = $this->storeVariant($this->sampleStorage, $sampleContent, ImageType::WEBP);
        $this->downloadStorage->storeBytes($downloadContent, ImagePathLayout::relativePath($downloadChecksum, $downloadExtension));
        return [
            'thumbFilename' => $thumbFilename,
            'sampleFilename' => $sampleFilename,
            'downloadFilename' => ImagePathLayout::fileName($downloadChecksum, $downloadExtension),
            'width' => imagesx($downloadImage),
            'height' => imagesy($downloadImage),
            'format' => $downloadExtension,
            'fileSize' => strlen($downloadContent),
        ];
    }

    private function decodeOriginal(string $content, ImageEntity $entity): GdImage
    {
        if (ImageDimensions::fromString($content) === null) {
            throw new RuntimeException(
                "Stored original of image {$entity->getId()} has invalid or over-limit dimensions."
            );
        }

        set_error_handler(
            static function (int $severity, string $message, string $file, int $line): never {
                throw new ErrorException($message, 0, $severity, $file, $line);
            }
        );
        try {
            $image = imagecreatefromstring($content);
        } finally {
            restore_error_handler();
        }

        if ($image === false) {
            throw new RuntimeException("Stored original of image {$entity->getId()} is not decodable image data.");
        }
        return $image;
    }

    private function deleteOriginalFile(string $fileName): void
    {
        $originalPath = $this->originalStoragePath . '/' . $fileName;
        try {
            if (!$this->fileSystemAccessService->fileExists($originalPath)) {
                return;
            }
            $this->fileSystemAccessService->deleteFile($originalPath);
        } catch (Throwable $e) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Could not delete original {$fileName}: {$e->getMessage()}"
            );
        }
    }

    /**
     * Re-encodes the download variant in its original format, except PNG which is
     * converted to pixel-lossless WebP as before. GD cannot reliably recover an image's
     * original encoder settings, so use a high JPEG quality (90, not the wasteful 100),
     * lossless WebP, and AVIF quality 75. Re-encoding also removes metadata such as EXIF.
     *
     * @return array{0: string, 1: ImageType} The download bytes and the format they are stored in.
     */
    private function buildDownloadContent(GdImage $downloadImage, ImageType $originalType): array
    {
        return match ($originalType) {
            ImageType::PNG => [$this->encode($downloadImage, ImageType::WEBP, IMG_WEBP_LOSSLESS), ImageType::WEBP],
            ImageType::JPEG => [$this->encode($downloadImage, ImageType::JPEG, 90), ImageType::JPEG],
            ImageType::WEBP => [$this->encode($downloadImage, ImageType::WEBP, IMG_WEBP_LOSSLESS), ImageType::WEBP],
            ImageType::AVIF => [$this->encode($downloadImage, ImageType::AVIF, 75), ImageType::AVIF],
        };
    }

    private function resolvePostProcessingStatus(ImageEntity $entity): ImageStatus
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

    /**
     * Writes pre-encoded variant bytes below the storage's base directory, named after
     * the SHA-256 checksum of the content itself (see ImagePathLayout), and returns the
     * stored file name.
     */
    private function storeVariant(ImageStorageService $storage, string $content, ImageType $imageType): string
    {
        $checksum = hash('sha256', $content);
        $storage->storeBytes($content, ImagePathLayout::relativePath($checksum, $imageType->getFileExtension()));
        return ImagePathLayout::fileName($checksum, $imageType->getFileExtension());
    }

    private function encode(GdImage $image, ImageType $imageType, int $quality): string
    {
        $obLevel = ob_get_level();
        ob_start();
        try {
            $success = match ($imageType) {
                ImageType::PNG => imagepng($image, null, 9),
                ImageType::JPEG => imagejpeg($image, null, $quality),
                ImageType::AVIF => imageavif($image, null, $quality),
                ImageType::WEBP => imagewebp($image, null, $quality),
            };
            $content = ob_get_clean();
        } finally {
            if (ob_get_level() > $obLevel) {
                ob_end_clean();
            }
        }
        if (!$success || $content === false || $content === '') {
            throw new RuntimeException("Failed to encode image as {$imageType->value} with quality $quality.");
        }
        return $content;
    }
}

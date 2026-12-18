<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use InvalidArgumentException;
use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Image\GeneratedImageVariants;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use Throwable;

/**
 * Moves generated variants into their content-addressed locations and records
 * their filenames in one immediate transaction. Rows are re-read inside the
 * transaction so a concurrent delete or delete-queue action made during encoding
 * is preserved and the stale worker copy never overwrites it. A later move or
 * save failure removes already-moved, unreferenced variant files and the
 * remaining temporary files.
 */
readonly class ImageVariantCommitter
{
    public function __construct(
        private ImageEntityService $imageEntityService,
        private ImageProcessingPolicy $processingPolicy,
        private ImageStorageService $thumbStorage,
        private ImageStorageService $sampleStorage,
        private ImageStorageService $downloadStorage,
        private FileSystemAccessService $fileSystemAccessService,
        private LoggingService $loggingService,
    ) {
    }

    /**
     * @param list<ImageEntity> $entities
     * @return int The number of rows saved.
     */
    public function persistVariants(array $entities, GeneratedImageVariants $variants): int
    {
        $processed = 0;
        /** @var list<array{variant: ImageFileVariant, filename: string, path: string}> $movedVariants */
        $movedVariants = [];

        try {
            $this->imageEntityService->runInTransaction(function () use (
                $entities,
                $variants,
                &$processed,
                &$movedVariants,
            ): void {
                $entitiesToSave = [];
                foreach ($entities as $staleEntity) {
                    $entityId = $staleEntity->getId();
                    if ($entityId === null) {
                        continue;
                    }
                    $currentEntity = $this->imageEntityService->findOneById($entityId);
                    if ($currentEntity === null || $currentEntity->isDeleted()) {
                        // Deleted or queued for deletion while the variants were encoded.
                        continue;
                    }
                    $entitiesToSave[] = $currentEntity;
                }
                if ($entitiesToSave === []) {
                    return;
                }

                $movedVariants[] = [
                    'variant' => ImageFileVariant::THUMB,
                    'filename' => $variants->thumbFilename,
                    'path' => $this->thumbStorage->moveTemporaryFile(
                        $variants->thumbTemporaryPath,
                        $variants->thumbRelativePath,
                    ),
                ];
                $movedVariants[] = [
                    'variant' => ImageFileVariant::SAMPLE,
                    'filename' => $variants->sampleFilename,
                    'path' => $this->sampleStorage->moveTemporaryFile(
                        $variants->sampleTemporaryPath,
                        $variants->sampleRelativePath,
                    ),
                ];
                $movedVariants[] = [
                    'variant' => ImageFileVariant::DOWNLOAD,
                    'filename' => $variants->downloadFilename,
                    'path' => $this->downloadStorage->moveTemporaryFile(
                        $variants->downloadTemporaryPath,
                        $variants->downloadRelativePath,
                    ),
                ];

                foreach ($entitiesToSave as $entity) {
                    $this->applyVariantMetadata($entity, $variants);
                    $this->imageEntityService->saveOrUpdate($entity);
                    $processed++;
                }
            });
        } catch (Throwable $throwable) {
            $this->deleteUnreferencedMovedVariants($movedVariants);
            throw $throwable;
        } finally {
            $this->deleteTemporaryPaths($variants->getTemporaryPaths());
        }

        return $processed;
    }

    private function applyVariantMetadata(ImageEntity $entity, GeneratedImageVariants $variants): void
    {
        $entity->setThumbFilename($variants->thumbFilename);
        $entity->setSampleFilename($variants->sampleFilename);
        $entity->setDownloadFilename($variants->downloadFilename);
        $entity->setWidth($variants->width);
        $entity->setHeight($variants->height);
        $entity->setFormat($variants->format);
        $entity->setFileSize($variants->fileSize);
        $this->processingPolicy->clearProcessingFailure($entity);
        if ($entity->getStatus() === ImageStatus::PENDING) {
            $entity->setStatus($this->processingPolicy->resolvePostProcessingStatus($entity));
        }
    }

    /**
     * Best-effort removal of final variant files moved before a later move, row
     * save, or commit failed. Content-addressed files may already be referenced by
     * another row, so each candidate is rechecked under the write lock.
     *
     * @param list<array{variant: ImageFileVariant, filename: string, path: string}> $movedVariants
     */
    private function deleteUnreferencedMovedVariants(array $movedVariants): void
    {
        if ($movedVariants === []) {
            return;
        }
        if ($this->imageEntityService->isInTransaction()) {
            // An outer transaction may still roll back a row that references these files.
            $this->loggingService->log(
                LogLevel::WARNING,
                'Skipped cleanup of moved image variants because an outer transaction is open.'
            );
            return;
        }

        try {
            $this->imageEntityService->runInTransaction(function () use ($movedVariants): void {
                foreach ($movedVariants as $moved) {
                    if ($this->hasVariantFilenameReference($moved['variant'], $moved['filename'])) {
                        continue;
                    }
                    try {
                        if (!$this->fileSystemAccessService->fileExists($moved['path'])) {
                            continue;
                        }
                        $this->fileSystemAccessService->deleteFile($moved['path']);
                    } catch (Throwable $throwable) {
                        $this->loggingService->log(
                            LogLevel::WARNING,
                            "Could not delete moved image variant {$moved['path']}: {$throwable->getMessage()}"
                        );
                    }
                }
            });
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                'Could not clean up moved image variants: ' . $throwable->getMessage()
            );
        }
    }

    private function hasVariantFilenameReference(ImageFileVariant $variant, string $filename): bool
    {
        return match ($variant) {
            ImageFileVariant::THUMB => $this->imageEntityService->hasThumbFilenameReference($filename),
            ImageFileVariant::SAMPLE => $this->imageEntityService->hasSampleFilenameReference($filename),
            ImageFileVariant::DOWNLOAD => $this->imageEntityService->hasDownloadFilenameReference($filename),
            ImageFileVariant::ORIGINAL => throw new InvalidArgumentException(
                'Original files are referenced by checksum, not by variant filename.'
            ),
        };
    }

    /** @param list<string> $paths */
    private function deleteTemporaryPaths(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                if ($this->fileSystemAccessService->fileExists($path)) {
                    $this->fileSystemAccessService->deleteFile($path);
                }
            } catch (Throwable $throwable) {
                $this->loggingService->log(
                    LogLevel::WARNING,
                    "Could not delete temporary image file $path: {$throwable->getMessage()}"
                );
            }
        }
    }
}

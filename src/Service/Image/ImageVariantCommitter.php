<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Image\GeneratedImageVariants;
use SmolCms\Data\Image\ImageFileReference;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\DB\ImageEntityService;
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
        private ImageFileCleanupService $imageFileCleanupService,
    ) {
    }

    /**
     * @param list<ImageEntity> $entities
     * @return int The number of rows saved.
     */
    public function persistVariants(array $entities, GeneratedImageVariants $variants): int
    {
        $processed = 0;
        /** @var list<ImageFileReference> $movedVariants */
        $movedVariants = [];

        try {
            $this->imageEntityService->runInTransaction(function () use (
                $entities,
                $variants,
                &$processed,
                &$movedVariants,
            ): void {
                $entitiesToSave = $this->loadActiveEntities($entities);
                if ($entitiesToSave === []) {
                    return;
                }

                $this->moveVariants($variants, $movedVariants);
                $processed = $this->saveEntitiesWithVariants($entitiesToSave, $variants);
            });
        } catch (Throwable $throwable) {
            $this->deleteUnreferencedMovedVariants($movedVariants);
            throw $throwable;
        } finally {
            $this->imageFileCleanupService->deleteTemporaryFiles($variants->getTemporaryPaths());
        }

        return $processed;
    }

    /**
     * Re-reads rows inside the transaction so a concurrent delete or delete-queue
     * action is respected and the stale worker copy never overwrites it.
     *
     * @param list<ImageEntity> $entities
     * @return list<ImageEntity>
     */
    private function loadActiveEntities(array $entities): array
    {
        $activeEntities = [];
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
            $activeEntities[] = $currentEntity;
        }
        return $activeEntities;
    }

    /**
     * Moves each variant into its content-addressed location and records it for
     * rollback as soon as the move succeeds.
     *
     * @param list<ImageFileReference> $movedVariants
     */
    private function moveVariants(GeneratedImageVariants $variants, array &$movedVariants): void
    {
        $movedVariants[] = $this->moveVariant(
            ImageFileVariant::THUMB,
            $this->thumbStorage,
            $variants->thumbFilename,
            $variants->thumbTemporaryPath,
            $variants->thumbRelativePath,
        );
        $movedVariants[] = $this->moveVariant(
            ImageFileVariant::SAMPLE,
            $this->sampleStorage,
            $variants->sampleFilename,
            $variants->sampleTemporaryPath,
            $variants->sampleRelativePath,
        );
        $movedVariants[] = $this->moveVariant(
            ImageFileVariant::DOWNLOAD,
            $this->downloadStorage,
            $variants->downloadFilename,
            $variants->downloadTemporaryPath,
            $variants->downloadRelativePath,
        );
    }

    private function moveVariant(
        ImageFileVariant $variant,
        ImageStorageService $storage,
        string $filename,
        string $temporaryPath,
        string $relativePath,
    ): ImageFileReference {
        return ImageFileReference::variant(
            $variant,
            $filename,
            $storage->moveTemporaryFile($temporaryPath, $relativePath),
        );
    }

    /**
     * @param list<ImageEntity> $entities
     */
    private function saveEntitiesWithVariants(array $entities, GeneratedImageVariants $variants): int
    {
        $processed = 0;
        foreach ($entities as $entity) {
            $this->applyVariantMetadata($entity, $variants);
            $this->imageEntityService->saveOrUpdate($entity);
            $processed++;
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
     * @param list<ImageFileReference> $movedVariants
     */
    private function deleteUnreferencedMovedVariants(array $movedVariants): void
    {
        $this->imageFileCleanupService->deleteUnreferencedFiles(
            $movedVariants,
            'Skipped cleanup of moved image variants because an outer transaction is open.',
            'Could not clean up moved image variants',
        );
    }
}

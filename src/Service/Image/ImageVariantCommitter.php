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

                $movedVariants[] = ImageFileReference::variant(
                    ImageFileVariant::THUMB,
                    $variants->thumbFilename,
                    $this->thumbStorage->moveTemporaryFile(
                        $variants->thumbTemporaryPath,
                        $variants->thumbRelativePath,
                    ),
                );
                $movedVariants[] = ImageFileReference::variant(
                    ImageFileVariant::SAMPLE,
                    $variants->sampleFilename,
                    $this->sampleStorage->moveTemporaryFile(
                        $variants->sampleTemporaryPath,
                        $variants->sampleRelativePath,
                    ),
                );
                $movedVariants[] = ImageFileReference::variant(
                    ImageFileVariant::DOWNLOAD,
                    $variants->downloadFilename,
                    $this->downloadStorage->moveTemporaryFile(
                        $variants->downloadTemporaryPath,
                        $variants->downloadRelativePath,
                    ),
                );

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
            $this->imageFileCleanupService->deleteTemporaryFiles($variants->getTemporaryPaths());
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

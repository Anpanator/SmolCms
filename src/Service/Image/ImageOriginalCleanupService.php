<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use Throwable;

/**
 * Bounded cleanup for completed and orphaned originals in the flat upload
 * directory. Every cleanup rechecks references and unlinks inside its own
 * immediate transaction. A cleanup that cannot commit leaves the original in
 * place so the next worker pass retries it. Cleanup is skipped while an outer
 * transaction is open, because an outer rollback could restore a row without
 * its original.
 */
readonly class ImageOriginalCleanupService
{
    public function __construct(
        private ImageEntityService $imageEntityService,
        private ImageProcessingPolicy $processingPolicy,
        private FileSystemAccessService $fileSystemAccessService,
        private LoggingService $loggingService,
        private string $originalStoragePath,
    ) {
    }

    /**
     * Bounded cleanup for originals that no processable row selects: completed rows
     * whose file deletion was interrupted, and files with no database row at all.
     * Keeps originals for queued, unprocessed rows so a restore can still process them.
     * Retained originals are skipped without consuming the batch budget so an orphan
     * or completed leftover sorting after them is still reached in the same pass.
     */
    public function cleanupOriginals(int $batchSize): void
    {
        if ($batchSize < 1) {
            return;
        }

        /** @var array<string, array{checksum: string, extension: string}> $parsedFiles */
        $parsedFiles = [];
        foreach ($this->fileSystemAccessService->listFiles($this->originalStoragePath) as $fileName) {
            $parsed = $this->parseOriginalFileName($fileName);
            if ($parsed === null) {
                continue;
            }
            $parsedFiles[$fileName] = $parsed;
        }
        if ($parsedFiles === []) {
            return;
        }

        $retainedFileNames = array_fill_keys(
            $this->imageEntityService->findRetainedOriginalFileNames(),
            true,
        );
        $examinedFiles = 0;
        foreach ($parsedFiles as $fileName => $parsed) {
            if (isset($retainedFileNames[$fileName])) {
                continue;
            }
            if ($examinedFiles >= $batchSize) {
                return;
            }
            $examinedFiles++;
            $this->cleanupOriginal($fileName, $parsed['checksum'], $parsed['extension']);
        }
    }

    /**
     * Rechecks references and unlinks one original inside the same immediate
     * transaction used by uploads and delete cleanup. A row that appeared after
     * the directory scan therefore either commits before the reference check
     * (and keeps its original) or writes the original again after cleanup.
     */
    public function cleanupOriginal(string $fileName, string $checksum, string $extension): void
    {
        if ($this->imageEntityService->isInTransaction()) {
            // An outer transaction has not committed the row changes yet; a later
            // worker pass retries after it commits, and a rollback stays consistent.
            $this->loggingService->log(
                LogLevel::WARNING,
                "Skipped original cleanup of $fileName because an outer transaction is open."
            );
            return;
        }

        try {
            $this->imageEntityService->runInTransaction(function () use ($fileName, $checksum, $extension): void {
                $entities = $this->imageEntityService->findByOriginalChecksum($checksum, $extension);
                if ($entities === []) {
                    $this->loggingService->log(
                        LogLevel::WARNING,
                        "Original $fileName has no matching database image; deleting the orphaned original."
                    );
                    $this->deleteOriginalFile($fileName);
                    return;
                }

                foreach ($entities as $entity) {
                    if (!$entity->isDeleted() && !$this->processingPolicy->isFullyProcessed($entity)) {
                        // A row created after the scheduler query; the next run processes it.
                        return;
                    }
                }
                if (!$this->areAllFullyProcessed($entities)) {
                    // Queued, unprocessed rows keep their original in case they are restored.
                    return;
                }

                $this->loggingService->log(
                    LogLevel::WARNING,
                    "Original $fileName is already fully processed; skipping processing and deleting it."
                );
                $this->deleteOriginalFile($fileName);
            });
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Could not clean original $fileName: {$throwable->getMessage()}"
            );
        }
    }

    /**
     * Deletes the original after the variant rows have committed. The reference
     * recheck and unlink run in a separate BEGIN IMMEDIATE transaction, so a row
     * that appeared after the worker transaction keeps its original. Unlink
     * failures are logged by deleteOriginalFile(); transaction failures are logged
     * here and leave the original for the next worker pass.
     */
    public function cleanupProcessedOriginal(string $fileName, string $checksum, string $extension): void
    {
        if ($this->imageEntityService->isInTransaction()) {
            // The row/variant changes are not yet committed in the outer transaction;
            // a later pass cleans the original after that transaction commits.
            $this->loggingService->log(
                LogLevel::WARNING,
                "Skipped post-processing original cleanup of $fileName because an outer transaction is open."
            );
            return;
        }

        try {
            $this->imageEntityService->runInTransaction(function () use ($fileName, $checksum, $extension): void {
                $currentEntities = $this->imageEntityService->findByOriginalChecksum($checksum, $extension);
                if ($currentEntities !== [] && !$this->areAllFullyProcessed($currentEntities)) {
                    // A queued, unprocessed row can still be restored; keep the original.
                    return;
                }
                $this->deleteOriginalFile($fileName);
            });
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Could not clean original $fileName after processing: {$throwable->getMessage()}"
            );
        }
    }

    /** @param list<ImageEntity> $entities */
    private function areAllFullyProcessed(array $entities): bool
    {
        foreach ($entities as $entity) {
            if (!$this->processingPolicy->isFullyProcessed($entity)) {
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
}

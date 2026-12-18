<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use DateTime;
use InvalidArgumentException;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Image\ImageProcessingCandidate;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use Throwable;

/**
 * Orchestrates one bounded worker pass. The candidate finder selects the next
 * pending or partially written rows, oldest first, so input work is bounded by
 * the batch rather than by the backlog. Duplicate reconciliation keeps the oldest
 * active row for an original, the generator encodes variants outside the database
 * write lock, and the committer moves the files and records them in one immediate
 * transaction. Original cleanup then runs in its own immediate transaction and
 * leaves the file for a later pass when cleanup fails.
 *
 * The executor's process lock is always taken before this service runs, so the
 * lock order is process lock -> DB write lock. A failure on one original is logged,
 * its retry metadata is updated, and the rest of the batch is still processed.
 * Quarantined rows are excluded from later candidate batches. Every pass first runs bounded
 * cleanup batches for completed and orphaned originals and for orphaned variant
 * files, even while candidates are pending or fail, so cleanup never starves
 * behind a busy or broken queue.
 */
class ImageProcessingService
{
    public function __construct(
        private ImageProcessingCandidateFinder $candidateFinder,
        private ImageEntityService $imageEntityService,
        private ImageDuplicateReconciler $duplicateReconciler,
        private ImageVariantGenerator $variantGenerator,
        private ImageVariantCommitter $variantCommitter,
        private ImageOriginalCleanupService $originalCleanupService,
        private ImageVariantCleanupService $variantCleanupService,
        private ImageProcessingPolicy $processingPolicy,
        private LoggingService $loggingService,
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

        $this->originalCleanupService->cleanupOriginals($batchSize);
        $this->variantCleanupService->cleanupVariants($batchSize);

        $candidates = $this->candidateFinder->findOriginalCandidates($batchSize);
        $processed = 0;
        foreach ($candidates as $candidate) {
            try {
                $processed += $this->processOriginal($candidate, max(0, $batchSize - $processed));
            } catch (Throwable $t) {
                $this->loggingService->log(
                    LogLevel::ERROR,
                    "Failed to process original {$candidate->fileName}: {$t->getMessage()}"
                );
            }
        }

        return $processed;
    }

    private function processOriginal(ImageProcessingCandidate $candidate, int $remainingBatchSize): int
    {
        if ($candidate->entities === []) {
            $this->originalCleanupService->cleanupOriginal(
                $candidate->fileName,
                $candidate->checksum,
                $candidate->extension,
            );
            return 0;
        }

        $entitiesToProcess = $candidate->entities;
        try {
            $entities = $this->duplicateReconciler->discardDuplicateEntities(
                $candidate->entities,
                $candidate->fileName,
            );

            $partialEntities = $entities
                |> array_filter(
                    ?,
                    fn(ImageEntity $entity): bool => !$this->processingPolicy->isFullyProcessed($entity),
                )
                |> array_values(...);

            if ($partialEntities === []) {
                $this->originalCleanupService->cleanupOriginal(
                    $candidate->fileName,
                    $candidate->checksum,
                    $candidate->extension,
                );
                return 0;
            }

            $entitiesToProcess = $partialEntities
                |> array_filter(?, static fn(ImageEntity $entity): bool => !$entity->isDeleted())
                |> array_values(...);
            $now = new DateTime();
            $entitiesToProcess = $entitiesToProcess
                |> array_filter(?, $this->processingPolicy->isRetryEligible(?, $now))
                |> array_values(...);
            if ($entitiesToProcess === []) {
                // Keep originals for queued, backoff-delayed, or quarantined records.
                return 0;
            }
            if ($remainingBatchSize === 0) {
                return 0;
            }
            $entitiesToProcess = array_slice($entitiesToProcess, 0, $remainingBatchSize);

            $variants = $this->variantGenerator->generate($candidate, $entitiesToProcess[0]);
            $processed = $this->variantCommitter->persistVariants($entitiesToProcess, $variants);
            $this->originalCleanupService->cleanupProcessedOriginal(
                $candidate->fileName,
                $candidate->checksum,
                $candidate->extension,
            );
            return $processed;
        } catch (Throwable $throwable) {
            $this->recordProcessingFailures($entitiesToProcess);
            throw $throwable;
        }
    }

    /** @param list<ImageEntity> $entities */
    private function recordProcessingFailures(array $entities): void
    {
        $now = new DateTime();
        $this->imageEntityService->runInTransaction(function () use ($entities, $now): void {
            foreach ($entities as $staleEntity) {
                $entityId = $staleEntity->getId();
                if ($entityId === null) {
                    continue;
                }
                $currentEntity = $this->imageEntityService->findOneById($entityId);
                if ($currentEntity === null
                    || $currentEntity->isDeleted()
                    || $this->processingPolicy->isFullyProcessed($currentEntity)
                    || !$this->processingPolicy->isRetryEligible($currentEntity, $now)
                ) {
                    continue;
                }
                $this->processingPolicy->applyProcessingFailure($currentEntity, $now);
                $this->imageEntityService->update($currentEntity);
            }
        });
    }
}

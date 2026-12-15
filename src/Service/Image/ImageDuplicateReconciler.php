<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\ImageEntityService;

/**
 * Keeps the oldest active record for an original and permanently removes newer
 * active duplicates that bypassed the upload-time checksum check. Queued records
 * are left untouched so they can still be restored. The deletes and audit entries
 * share one transaction.
 */
readonly class ImageDuplicateReconciler
{
    public function __construct(
        private ImageEntityService $imageEntityService,
        private AuditLogService $auditLogService,
        private LoggingService $loggingService,
    ) {
    }

    /**
     * @param list<ImageEntity> $entities Sorted oldest first.
     * @return list<ImageEntity>
     */
    public function discardDuplicateEntities(array $entities, string $fileName): array
    {
        $activeEntities = $entities
            |> array_filter(?, static fn(ImageEntity $entity): bool => !$entity->isDeleted())
            |> array_values(...);
        if (count($activeEntities) <= 1) {
            return $entities;
        }

        $canonical = $activeEntities[0];
        $canonicalId = (int)$canonical->getId();
        $discardedIds = [];
        $this->imageEntityService->runInTransaction(function () use (
            $activeEntities,
            $canonicalId,
            &$discardedIds,
        ): void {
            $contexts = [];
            foreach (array_slice($activeEntities, 1) as $duplicate) {
                $duplicateId = $duplicate->getId();
                if ($duplicateId === null) {
                    continue;
                }
                $this->imageEntityService->deleteById($duplicateId);
                $discardedIds[] = $duplicateId;
                $contexts[] = sprintf('image_id=%d;duplicate_of=%d', $duplicateId, $canonicalId);
            }
            if ($contexts !== []) {
                $this->auditLogService->recordMany(
                    null,
                    AuditActionType::IMAGE_DUPLICATE_DELETED,
                    $contexts,
                );
            }
        });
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

        return $entities
            |> array_filter(?, static fn(ImageEntity $entity): bool => !isset($discardedLookup[$entity->getId()]))
            |> array_values(...);
    }
}

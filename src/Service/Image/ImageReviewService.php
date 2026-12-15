<?php
declare(strict_types=1);

namespace SmolCms\Service\Image;

use InvalidArgumentException;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\File\FileSystemAccessService;
use Throwable;

/**
 * Image moderation: review queue listing, approval and rejection, plus the
 * delete queue (soft-deleted images) with restore and permanent deletion.
 *
 * approve() is idempotent: approving an image that is not PENDING_REVIEW anymore
 * (e.g. already ACCEPTED) is a no-op success. reject() permanently deletes only
 * an unqueued PENDING_REVIEW image; every other status is left untouched and
 * reported as not found. File deletion is best-effort — missing or undeletable
 * files never abort the row deletion and are logged instead.
 *
 * queueForDeletion() hides an image from every regular view while keeping its
 * row and files so it can be restored; deleteQueued() removes it for real and
 * requires the deletion marker. Queueing an already queued image and restoring
 * an unqueued image are idempotent no-ops; only actual state changes write an
 * audit entry.
 */
readonly class ImageReviewService
{

    /**
     * Upper bound for one moderation queue response. Both queues are ordered,
     * so the UI can show a stable window without loading every matching row.
     */
    public const int QUEUE_LIMIT = 200;

    public function __construct(
        private ImageEntityService      $imageEntityService,
        private ImageQueryService       $imageQueryService,
        private UserService             $userService,
        private LoggingService          $loggingService,
        private FileSystemAccessService $fileSystemAccessService,
        private AuditLogService         $auditLogService,
    )
    {
    }

    /**
     * Review queue entries for all visible PENDING_REVIEW images, oldest first.
     *
     * @return list<array{id: int, thumbSrc: ?string, sampleSrc: ?string, uploadDate: string, uploaderId: ?int, uploader: ?string}>
     */
    public function getReviewQueue(): array
    {
        return $this->mapQueueEntries(
            $this->imageEntityService->findReviewQueue(self::QUEUE_LIMIT)
        );
    }

    /**
     * Delete queue entries for all soft-deleted images, most recently queued first.
     *
     * @return list<array{id: int, thumbSrc: ?string, sampleSrc: ?string, uploadDate: string, uploaderId: ?int, uploader: ?string}>
     */
    public function getDeletionQueue(): array
    {
        return $this->mapQueueEntries(
            $this->imageEntityService->findDeletionQueue(self::QUEUE_LIMIT)
        );
    }

    /**
     * Moves an image to the delete queue without deleting its row or files.
     * Returns false only for an unknown id; queueing an already queued image is
     * an idempotent no-op success. Only an actual state change writes an audit
     * entry.
     */
    public function queueForDeletion(int $id, ?int $actorId = null): bool
    {
        return $this->imageEntityService->runInTransaction(function () use ($id, $actorId): bool {
            $entity = $this->imageEntityService->findOneById($id);
            if ($entity === null) {
                return false;
            }
            if ($entity->isDeleted()) {
                return true;
            }
            $entity->queueForDeletion();
            $this->imageEntityService->update($entity);
            $this->recordImageAudit($actorId, AuditActionType::IMAGE_QUEUED_FOR_DELETION, $id);
            return true;
        });
    }

    /**
     * Restores an image from the delete queue, making it visible again
     * according to its lifecycle status. Returns false only for an unknown id;
     * restoring an image that is not queued is an idempotent no-op success.
     * Only an actual state change writes an audit entry.
     */
    public function restore(int $id, ?int $actorId = null): bool
    {
        return $this->imageEntityService->runInTransaction(function () use ($id, $actorId): bool {
            $entity = $this->imageEntityService->findOneById($id);
            if ($entity === null) {
                return false;
            }
            if (!$entity->isDeleted()) {
                return true;
            }
            $entity->restoreFromDeletionQueue();
            $this->imageEntityService->update($entity);
            $this->recordImageAudit($actorId, AuditActionType::IMAGE_RESTORED, $id);
            return true;
        });
    }

    /**
     * Approves an image. Returns false only for an unknown id; for an image that is
     * no longer PENDING_REVIEW the call is an idempotent no-op and returns true.
     * Only an actual status change writes an audit entry.
     */
    public function approve(int $id, ?int $actorId = null): bool
    {
        return $this->imageEntityService->runInTransaction(function () use ($id, $actorId): bool {
            $entity = $this->imageEntityService->findOneById($id);
            if ($entity === null) {
                return false;
            }
            if ($entity->getStatus() !== ImageStatus::PENDING_REVIEW) {
                return true;
            }
            $entity->setStatus(ImageStatus::ACCEPTED);
            $this->imageEntityService->update($entity);
            $this->recordImageAudit($actorId, AuditActionType::IMAGE_APPROVED, $id);
            return true;
        });
    }

    /**
     * Rejects a pending-review image: deletes the database row and all related
     * image files (original, thumb, sample, download). Returns false for an
     * unknown id, for any other status, and for an image already waiting in the
     * delete queue; those images are not modified. File collection and row
     * deletion share one transaction, so a worker save cannot add a variant to
     * the row between them, and the audit entry commits with the deletion.
     */
    public function reject(int $id, ?int $actorId = null): bool
    {
        $files = $this->imageEntityService->runInTransaction(function () use ($id, $actorId): ?array {
            $entity = $this->imageEntityService->findOneById($id);
            if ($entity === null
                || $entity->getStatus() !== ImageStatus::PENDING_REVIEW
                || $entity->isDeleted()
            ) {
                return null;
            }
            $files = $this->collectImageFilesForDeletion($entity);
            $this->imageEntityService->deleteById($id);
            $this->recordImageAudit($actorId, AuditActionType::IMAGE_REJECTED, $id);
            return $files;
        });
        if ($files === null) {
            return false;
        }
        $this->deleteImageFilesAfterCommit($files);
        return true;
    }

    /**
     * Permanently deletes an image that is waiting in the delete queue: deletes
     * the database row and all related image files (original, thumb, sample,
     * download). Returns false for an unknown id and for an image that is not
     * queued for deletion.
     */
    public function deleteQueued(int $id, ?int $actorId = null): bool
    {
        $files = $this->imageEntityService->runInTransaction(function () use ($id, $actorId): ?array {
            $entity = $this->imageEntityService->findOneById($id);
            if ($entity === null || !$entity->isDeleted()) {
                return null;
            }
            $this->imageEntityService->deleteById($id);
            $this->recordImageAudit($actorId, AuditActionType::IMAGE_DELETED, $id);
            return $this->collectImageFilesForDeletion($entity);
        });
        if ($files === null) {
            return false;
        }
        $this->deleteImageFilesAfterCommit($files);
        return true;
    }

    /**
     * Permanently deletes every image currently visible in the delete queue.
     * The queue is bounded to QUEUE_LIMIT rows; callers can repeat the request
     * for a larger backlog.
     *
     * @return list<int> IDs of images deleted from the queue
     */
    public function deleteAllQueued(?int $actorId = null): array
    {
        $result = $this->imageEntityService->runInTransaction(function () use ($actorId): array {
            $deletedIds = [];
            $deletedEntities = [];
            foreach ($this->imageEntityService->findDeletionQueue(self::QUEUE_LIMIT) as $entity) {
                $id = $entity->getId();
                if ($id === null || !$entity->isDeleted()) {
                    continue;
                }
                $this->imageEntityService->deleteById($id);
                $deletedIds[] = $id;
                $deletedEntities[] = $entity;
            }
            if ($deletedIds !== []) {
                $this->auditLogService->recordMany(
                    $actorId,
                    AuditActionType::IMAGE_DELETED,
                    array_map(self::imageAuditContext(...), $deletedIds),
                );
            }

            $files = [];
            foreach ($deletedEntities as $entity) {
                array_push($files, ...$this->collectImageFilesForDeletion($entity));
            }
            return ['ids' => $deletedIds, 'files' => $files];
        });

        $this->deleteImageFilesAfterCommit($result['files']);
        return $result['ids'];
    }

    /**
     * @param array<ImageEntity> $entities
     * @return list<array{id: int, thumbSrc: ?string, sampleSrc: ?string, uploadDate: string, uploaderId: ?int, uploader: ?string}>
     */
    private function mapQueueEntries(array $entities): array
    {
        $userIds = [];
        foreach ($entities as $entity) {
            $userIds[$entity->getUserId()] = $entity->getUserId();
        }
        $uploaders = $this->userService->findByIds(array_values($userIds));

        return array_map(
            function (ImageEntity $entity) use ($uploaders): array {
                $uploader = $uploaders[$entity->getUserId()] ?? null;
                return [
                    'id' => $entity->getId(),
                    'thumbSrc' => $this->imageQueryService->getThumbSrc($entity),
                    'sampleSrc' => $this->imageQueryService->getSampleSrc($entity),
                    'uploadDate' => $entity->getUploadDate()->format(DateTimeFormat::SQL),
                    'uploaderId' => $uploader?->getId(),
                    'uploader' => $uploader?->getDisplayName(),
                ];
            },
            $entities
        );
    }

    private function recordImageAudit(?int $actorId, AuditActionType $actionType, int $imageId): void
    {
        $this->auditLogService->record($actorId, $actionType, self::imageAuditContext($imageId));
    }

    private static function imageAuditContext(int $imageId): string
    {
        return "image_id=$imageId";
    }

    /**
     * Collects every candidate file of the deleted row. The post-commit cleanup
     * makes the actual reference decision under the write lock, so this method
     * deliberately performs no database reads.
     *
     * @return list<array{path: string, image: ImageEntity, variant: ImageFileVariant}>
     */
    private function collectImageFilesForDeletion(ImageEntity $entity): array
    {
        $files = [
            [
                'path' => IMAGE_STORAGE_DIR . '/' . ImagePathLayout::originalRelativePath(
                    $entity->getChecksum(),
                    $entity->getOriginalExtension()
                ),
                'variant' => ImageFileVariant::ORIGINAL,
            ],
        ];
        $variantFileNames = [
            IMAGE_THUMB_DIR => [$entity->getThumbFilename(), ImageFileVariant::THUMB],
            IMAGE_SAMPLE_DIR => [$entity->getSampleFilename(), ImageFileVariant::SAMPLE],
            IMAGE_DOWNLOAD_DIR => [$entity->getDownloadFilename(), ImageFileVariant::DOWNLOAD],
        ];
        foreach ($variantFileNames as $baseDir => [$fileName, $variant]) {
            if ($fileName === null) {
                continue;
            }
            try {
                $relativePath = ImagePathLayout::relativePathForFileName($fileName);
            } catch (InvalidArgumentException) {
                // A malformed stored name has no safe path below the variant directory.
                $this->loggingService->log(
                    LogLevel::WARNING,
                    sprintf(
                        'Skipped image %d variant %s because its stored filename is not a valid '
                        . 'content-addressed name.',
                        $entity->getId() ?? 0,
                        $variant->name,
                    ),
                );
                continue;
            }
            $files[] = [
                'path' => $baseDir . '/' . $relativePath,
                'variant' => $variant,
            ];
        }

        $paths = [];
        foreach ($files as ['path' => $path, 'variant' => $variant]) {
            $paths[] = ['path' => $path, 'image' => $entity, 'variant' => $variant];
        }
        return $paths;
    }

    /**
     * Deletes files after the row deletion and its audit entry have committed.
     *
     * The fresh reference check and the unlink run inside one BEGIN IMMEDIATE
     * transaction. Uploads and worker variant saves use the same write lock, so
     * the operations serialize:
     * - an upload or worker commit that happened first is visible to the recheck,
     *   so its original or variant filename protects the file;
     * - if this cleanup acquires the lock first, it unlinks the old path and the
     *   waiting writer then writes the row/file again.
     * A recheck outside the transaction leaves a check-to-unlink race.
     *
     * The original is protected by checksum, while each variant is protected
     * only by its recorded filename. A same-original upload can regenerate the
     * variants, so keeping unreferenced variant files would leak orphans.
     *
     * Cleanup is best-effort after the committed delete: lock or file failures
     * are logged and never turn the successful delete into an error response.
     * An already open outer transaction means the delete itself is not committed
     * yet, so unlinking now could make an outer rollback restore the row without
     * its files; that case is skipped and logged.
     *
     * @param list<array{path: string, image: ImageEntity, variant: ImageFileVariant}> $files
     */
    protected function deleteImageFilesAfterCommit(array $files): void
    {
        if ($files === []) {
            return;
        }
        if ($this->imageEntityService->isInTransaction()) {
            $this->loggingService->log(
                LogLevel::WARNING,
                'Skipped post-commit image file cleanup because an outer transaction is open.',
            );
            return;
        }

        try {
            $this->imageEntityService->runInTransaction(function () use ($files): void {
                foreach ($files as ['path' => $path, 'image' => $image, 'variant' => $variant]) {
                    if ($this->imageEntityService->hasOtherImageReference($image, $variant)) {
                        continue;
                    }
                    try {
                        if (!$this->fileSystemAccessService->fileExists($path)) {
                            continue;
                        }
                        $this->fileSystemAccessService->deleteFile($path);
                    } catch (FileAccessException) {
                        $this->loggingService->log(
                            LogLevel::WARNING,
                            sprintf(
                                'Could not delete image file "%s" of image %d.',
                                $path,
                                $image->getId() ?? 0,
                            )
                        );
                    }
                }
            });
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                'Could not complete post-commit image file cleanup: ' . $throwable->getMessage(),
            );
        }
    }
}

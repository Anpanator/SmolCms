<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use LogicException;
use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Image\ImageFileReference;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use Throwable;

/**
 * Shared safety boundary for content-addressed image file cleanup. Reference
 * lookups map each ImageFileVariant to its protecting row fields: originals by
 * checksum and extension, generated variants by recorded filename.
 *
 * Filesystem effects are not transactional, so deletion rechecks references
 * inside an immediate write transaction. Cleanup is skipped while an outer
 * transaction is open, because its rollback could restore the referencing row.
 * Reference checks, unlinks, and transaction failures are logged and never
 * propagated.
 */
readonly class ImageFileCleanupService
{
    public function __construct(
        private ImageEntityService $imageEntityService,
        private FileSystemAccessService $fileSystemAccessService,
        private LoggingService $loggingService,
    ) {
    }

    /**
     * Runs one cleanup action inside an immediate write transaction unless an
     * outer transaction is already open, in which case the action is skipped
     * and logged. Transaction failures are logged and swallowed so they never
     * mask the caller's result.
     *
     * @param callable(): void $cleanup
     */
    public function runCleanup(
        string $outerTransactionLogMessage,
        string $failureLogMessage,
        callable $cleanup,
    ): void {
        if ($this->imageEntityService->isInTransaction()) {
            $this->loggingService->log(LogLevel::WARNING, $outerTransactionLogMessage);
            return;
        }

        try {
            $this->imageEntityService->runInTransaction($cleanup);
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "$failureLogMessage: {$throwable->getMessage()}",
            );
        }
    }

    /**
     * Best-effort removal of files whose references are rechecked inside one
     * immediate write transaction. Returns the number of files actually unlinked.
     *
     * @param list<ImageFileReference> $files
     * @param (callable(ImageFileReference): void)|null $beforeDelete Runs inside
     *        the transaction after no reference was found and before unlinking.
     */
    public function deleteUnreferencedFiles(
        array $files,
        string $outerTransactionLogMessage,
        string $failureLogMessage,
        ?callable $beforeDelete = null,
    ): int {
        if ($files === []) {
            return 0;
        }
        $deletedCount = 0;
        $this->runCleanup(
            $outerTransactionLogMessage,
            $failureLogMessage,
            function () use ($files, $beforeDelete, &$deletedCount): void {
                foreach ($files as $file) {
                    if ($this->hasReference($file)) {
                        continue;
                    }
                    if ($beforeDelete !== null) {
                        $beforeDelete($file);
                    }
                    if ($this->deleteFileIfExists($file->path)) {
                        $deletedCount++;
                    }
                }
            },
        );
        return $deletedCount;
    }

    /**
     * Deletes one image file when it exists. Failure is logged and swallowed so
     * cleanup cannot turn a committed database change into an error.
     */
    public function deleteFileIfExists(string $path): bool
    {
        try {
            if (!$this->fileSystemAccessService->fileExists($path)) {
                return false;
            }
            $this->fileSystemAccessService->deleteFile($path);
            return true;
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Could not delete image file $path: {$throwable->getMessage()}",
            );
            return false;
        }
    }

    /**
     * Deletes temporary generation files that are never referenced by rows.
     *
     * @param list<string> $paths
     */
    public function deleteTemporaryFiles(array $paths): void
    {
        foreach ($paths as $path) {
            $this->deleteFileIfExists($path);
        }
    }

    private function hasReference(ImageFileReference $file): bool
    {
        if ($file->variant === ImageFileVariant::ORIGINAL) {
            if ($file->checksum === null || $file->extension === null) {
                throw new LogicException('Original image file reference requires checksum and extension.');
            }
            return $this->imageEntityService->hasOriginalReference($file->checksum, $file->extension);
        }
        return $this->imageEntityService->hasVariantFilenameReference($file->variant, $file->fileName);
    }
}

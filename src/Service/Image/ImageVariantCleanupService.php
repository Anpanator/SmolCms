<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use InvalidArgumentException;
use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use Throwable;

/**
 * Bounded cleanup for orphaned variant files left behind when a worker is
 * terminated while encoding or committing. Temporary files use random tokens and
 * live next to their content-addressed destination, so a retry never overwrites
 * them. Final content-addressed variants are deleted only after rechecking
 * inside the immediate write transaction that no image row references the
 * filename. The worker runs this at the start of every pass while holding its
 * processing lock.
 */
readonly class ImageVariantCleanupService
{
    public function __construct(
        private ImageStorageService $thumbStorage,
        private ImageStorageService $sampleStorage,
        private ImageStorageService $downloadStorage,
        private ImageEntityService $imageEntityService,
        private FileSystemAccessService $fileSystemAccessService,
        private LoggingService $loggingService,
    ) {
    }

    /**
     * Examines at most $batchSize temporary or unreferenced final variant files
     * across the thumbnail, sample, and download stores. Referenced final
     * variants are skipped without consuming the batch so later orphans are
     * still reached. Scanning and deletion failures are logged and do not abort
     * the rest of the cleanup or the worker pass.
     */
    public function cleanupVariants(int $batchSize): void
    {
        if ($batchSize < 1) {
            return;
        }

        $examinedCount = 0;
        foreach ([
            ['variant' => ImageFileVariant::THUMB, 'storage' => $this->thumbStorage],
            ['variant' => ImageFileVariant::SAMPLE, 'storage' => $this->sampleStorage],
            ['variant' => ImageFileVariant::DOWNLOAD, 'storage' => $this->downloadStorage],
        ] as $store) {
            if ($examinedCount >= $batchSize) {
                return;
            }
            $examinedCount += $this->cleanupStore(
                $store['variant'],
                $store['storage'],
                $batchSize - $examinedCount,
            );
        }
    }

    private function cleanupStore(ImageFileVariant $variant, ImageStorageService $storage, int $remaining): int
    {
        $basePath = $storage->getStoragePath();
        try {
            if (!$this->fileSystemAccessService->directoryExists($basePath)) {
                return 0;
            }
            $shardNames = $this->fileSystemAccessService->listDirectories($basePath);
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Could not scan image variants in $basePath: {$throwable->getMessage()}"
            );
            return 0;
        }

        /** @var array<string, true>|null $referencedFileNames */
        $referencedFileNames = null;
        $referenceScanFailed = false;
        $examined = 0;
        foreach ($shardNames as $shardName) {
            if ($examined >= $remaining) {
                return $examined;
            }
            if (preg_match('/\A[0-9a-f]{2}\z/', $shardName) !== 1) {
                continue;
            }
            $shardPath = $basePath . '/' . $shardName;
            try {
                $fileNames = $this->fileSystemAccessService->listFiles($shardPath);
            } catch (Throwable $throwable) {
                $this->loggingService->log(
                    LogLevel::WARNING,
                    "Could not scan image variants in $shardPath: {$throwable->getMessage()}"
                );
                continue;
            }
            foreach ($fileNames as $fileName) {
                if ($examined >= $remaining) {
                    return $examined;
                }
                if (ImagePathLayout::isTemporaryFileName($fileName)) {
                    $examined++;
                    $this->deleteTemporaryVariant($shardPath . '/' . $fileName);
                    continue;
                }
                if (!ImagePathLayout::isStoredFileName($fileName)) {
                    continue;
                }
                if ($referencedFileNames === null && !$referenceScanFailed) {
                    try {
                        $referencedFileNames = array_fill_keys(
                            $this->imageEntityService->findReferencedVariantFileNames($variant),
                            true,
                        );
                    } catch (Throwable $throwable) {
                        $referenceScanFailed = true;
                        $this->loggingService->log(
                            LogLevel::WARNING,
                            "Could not load image variant references for $basePath: {$throwable->getMessage()}"
                        );
                    }
                }
                if ($referenceScanFailed || isset($referencedFileNames[$fileName])) {
                    continue;
                }
                $examined++;
                $this->cleanupUnreferencedVariant($variant, $fileName, $shardPath . '/' . $fileName);
            }
        }
        return $examined;
    }

    private function deleteTemporaryVariant(string $path): void
    {
        try {
            if ($this->fileSystemAccessService->deleteFileIfExists($path)) {
                $this->loggingService->log(
                    LogLevel::WARNING,
                    "Stale temporary image variant $path was left by an interrupted worker; deleting it."
                );
            }
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Could not delete stale temporary image variant $path: {$throwable->getMessage()}"
            );
        }
    }

    private function cleanupUnreferencedVariant(
        ImageFileVariant $variant,
        string $fileName,
        string $path,
    ): void {
        if ($this->imageEntityService->isInTransaction()) {
            // An outer transaction may still roll back a row change; a later
            // worker pass retries after it commits, and a rollback stays consistent.
            $this->loggingService->log(
                LogLevel::WARNING,
                "Skipped variant cleanup of $path because an outer transaction is open."
            );
            return;
        }

        try {
            $this->imageEntityService->runInTransaction(function () use ($variant, $fileName, $path): void {
                if ($this->hasVariantFilenameReference($variant, $fileName)) {
                    return;
                }
                $this->loggingService->log(
                    LogLevel::WARNING,
                    "Image variant $path has no matching database image; deleting the orphaned variant."
                );
                $this->deleteVariantFile($path);
            });
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Could not clean image variant $path: {$throwable->getMessage()}"
            );
        }
    }

    private function hasVariantFilenameReference(ImageFileVariant $variant, string $fileName): bool
    {
        return match ($variant) {
            ImageFileVariant::THUMB => $this->imageEntityService->hasThumbFilenameReference($fileName),
            ImageFileVariant::SAMPLE => $this->imageEntityService->hasSampleFilenameReference($fileName),
            ImageFileVariant::DOWNLOAD => $this->imageEntityService->hasDownloadFilenameReference($fileName),
            ImageFileVariant::ORIGINAL => throw new InvalidArgumentException(
                'Original files are referenced by checksum, not by variant filename.'
            ),
        };
    }

    private function deleteVariantFile(string $path): void
    {
        try {
            $this->fileSystemAccessService->deleteFileIfExists($path);
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Could not delete image variant $path: {$throwable->getMessage()}"
            );
        }
    }
}

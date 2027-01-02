<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Image\ImageFileReference;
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
 * filename. The explicit cleanup CLI command runs this while holding the shared
 * image processing lock; continuous worker passes do not scan variant stores.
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
        private ImageFileCleanupService $imageFileCleanupService,
    ) {
    }

    /**
     * Examines at most $batchSize temporary or unreferenced final variant files
     * across the thumbnail, sample, and download stores. Referenced final
     * variants are skipped without consuming the batch so later orphans are
     * still reached. Scanning and deletion failures are logged and do not abort
     * the rest of the cleanup.
     *
     * @return array{candidates: int, deleted: int}
     */
    public function cleanupVariants(int $batchSize): array
    {
        if ($batchSize < 1) {
            return ['candidates' => 0, 'deleted' => 0];
        }

        $candidates = 0;
        $deleted = 0;
        foreach ([
            ['variant' => ImageFileVariant::THUMB, 'storage' => $this->thumbStorage],
            ['variant' => ImageFileVariant::SAMPLE, 'storage' => $this->sampleStorage],
            ['variant' => ImageFileVariant::DOWNLOAD, 'storage' => $this->downloadStorage],
        ] as $store) {
            if ($candidates >= $batchSize) {
                break;
            }
            $candidates += $this->cleanupStore(
                $store['variant'],
                $store['storage'],
                $batchSize - $candidates,
                $deleted,
            );
        }
        return ['candidates' => $candidates, 'deleted' => $deleted];
    }

    private function cleanupStore(
        ImageFileVariant $variant,
        ImageStorageService $storage,
        int $remaining,
        int &$deleted,
    ): int {
        $basePath = $storage->getStoragePath();
        $shardNames = $this->listShardNames($basePath);
        if ($shardNames === null) {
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
            $shardPath = $this->resolveShardPath($basePath, $shardName);
            if ($shardPath === null) {
                continue;
            }
            $examined += $this->cleanupShard(
                $variant,
                $basePath,
                $shardPath,
                $remaining - $examined,
                $referencedFileNames,
                $referenceScanFailed,
                $deleted,
            );
        }
        return $examined;
    }

    /**
     * @return list<string>|null
     */
    private function listShardNames(string $basePath): ?array
    {
        try {
            if (!$this->fileSystemAccessService->directoryExists($basePath)) {
                return [];
            }
            return $this->fileSystemAccessService->listDirectories($basePath);
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Could not scan image variants in $basePath: {$throwable->getMessage()}"
            );
            return null;
        }
    }

    private function resolveShardPath(string $basePath, string $shardName): ?string
    {
        if (preg_match('/\A[0-9a-f]{2}\z/', $shardName) !== 1) {
            return null;
        }
        return $basePath . '/' . $shardName;
    }

    /**
     * @param array<string, true>|null $referencedFileNames
     */
    private function cleanupShard(
        ImageFileVariant $variant,
        string $basePath,
        string $shardPath,
        int $remaining,
        ?array &$referencedFileNames,
        bool &$referenceScanFailed,
        int &$deleted,
    ): int {
        $fileNames = $this->listShardFiles($shardPath);
        if ($fileNames === null) {
            return 0;
        }

        $examined = 0;
        foreach ($fileNames as $fileName) {
            if ($examined >= $remaining) {
                return $examined;
            }
            $examined += $this->cleanupFile(
                $variant,
                $basePath,
                $shardPath,
                $fileName,
                $referencedFileNames,
                $referenceScanFailed,
                $deleted,
            );
        }
        return $examined;
    }

    /**
     * @return list<string>|null
     */
    private function listShardFiles(string $shardPath): ?array
    {
        try {
            return $this->fileSystemAccessService->listFiles($shardPath);
        } catch (Throwable $throwable) {
            $this->loggingService->log(
                LogLevel::WARNING,
                "Could not scan image variants in $shardPath: {$throwable->getMessage()}"
            );
            return null;
        }
    }

    /**
     * @param array<string, true>|null $referencedFileNames
     */
    private function cleanupFile(
        ImageFileVariant $variant,
        string $basePath,
        string $shardPath,
        string $fileName,
        ?array &$referencedFileNames,
        bool &$referenceScanFailed,
        int &$deleted,
    ): int {
        $path = $shardPath . '/' . $fileName;
        if (ImagePathLayout::isTemporaryFileName($fileName)) {
            if ($this->deleteTemporaryVariant($path)) {
                $deleted++;
            }
            return 1;
        }
        if (!ImagePathLayout::isStoredFileName($fileName)) {
            return 0;
        }
        $this->loadReferencesIfNeeded($variant, $basePath, $referencedFileNames, $referenceScanFailed);
        if ($referenceScanFailed || isset($referencedFileNames[$fileName])) {
            return 0;
        }
        $deleted += $this->cleanupUnreferencedVariant($variant, $fileName, $path);
        return 1;
    }

    /**
     * Loads the referenced variant filenames on the first stored file of a store.
     *
     * @param array<string, true>|null $referencedFileNames
     */
    private function loadReferencesIfNeeded(
        ImageFileVariant $variant,
        string $basePath,
        ?array &$referencedFileNames,
        bool &$referenceScanFailed,
    ): void {
        if ($referencedFileNames !== null || $referenceScanFailed) {
            return;
        }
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

    private function deleteTemporaryVariant(string $path): bool
    {
        if (!$this->imageFileCleanupService->deleteFileIfExists($path)) {
            return false;
        }
        $this->loggingService->log(
            LogLevel::WARNING,
            "Stale temporary image variant $path was left by an interrupted worker; deleting it."
        );
        return true;
    }

    private function cleanupUnreferencedVariant(
        ImageFileVariant $variant,
        string $fileName,
        string $path,
    ): int {
        return $this->imageFileCleanupService->deleteUnreferencedFiles(
            [ImageFileReference::variant($variant, $fileName, $path)],
            "Skipped variant cleanup of $path because an outer transaction is open.",
            "Could not clean image variant $path",
            function () use ($path): void {
                $this->loggingService->log(
                    LogLevel::WARNING,
                    "Image variant $path has no matching database image; deleting the orphaned variant."
                );
            },
        );
    }
}

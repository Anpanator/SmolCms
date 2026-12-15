<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use SmolCms\Data\Constant\LogLevel;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\File\FileSystemAccessService;
use Throwable;

/**
 * Bounded cleanup for temporary variant files left behind when a worker is
 * terminated while encoding. Temporary files use random tokens and live next to
 * their content-addressed destination, so a retry never overwrites them. The
 * worker runs this at the start of every pass while holding its processing lock,
 * when no other worker can be writing a temporary variant.
 */
readonly class ImageTemporaryVariantCleanupService
{
    public function __construct(
        private ImageStorageService $thumbStorage,
        private ImageStorageService $sampleStorage,
        private ImageStorageService $downloadStorage,
        private FileSystemAccessService $fileSystemAccessService,
        private LoggingService $loggingService,
    ) {
    }

    /**
     * Examines at most $batchSize temporary variant files across the thumbnail,
     * sample, and download stores. Scanning and deletion failures are logged and
     * do not abort the rest of the cleanup or the worker pass.
     */
    public function cleanupTemporaryFiles(int $batchSize): void
    {
        if ($batchSize < 1) {
            return;
        }

        $examinedCount = 0;
        foreach ([$this->thumbStorage, $this->sampleStorage, $this->downloadStorage] as $storage) {
            if ($examinedCount >= $batchSize) {
                return;
            }
            $examinedCount += $this->cleanupStorage($storage, $batchSize - $examinedCount);
        }
    }

    private function cleanupStorage(ImageStorageService $storage, int $remaining): int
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
                "Could not scan temporary image variants in $basePath: {$throwable->getMessage()}"
            );
            return 0;
        }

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
                    "Could not scan temporary image variants in $shardPath: {$throwable->getMessage()}"
                );
                continue;
            }
            foreach ($fileNames as $fileName) {
                if ($examined >= $remaining) {
                    return $examined;
                }
                if (!ImagePathLayout::isTemporaryFileName($fileName)) {
                    continue;
                }
                $examined++;
                $path = $shardPath . '/' . $fileName;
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
        }
        return $examined;
    }
}

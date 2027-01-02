<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use RuntimeException;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageFileCleanupService;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\Service\Image\ImageVariantCleanupService;

/**
 * ImageVariantCleanupService double that delegates to the real cleanup unless
 * its injected control is toggled to fail for a CLI error-handling test.
 */
readonly class FailableImageVariantCleanupService extends ImageVariantCleanupService
{
    public function __construct(
        ImageStorageService $thumbStorage,
        ImageStorageService $sampleStorage,
        ImageStorageService $downloadStorage,
        ImageEntityService $imageEntityService,
        FileSystemAccessService $fileSystemAccessService,
        LoggingService $loggingService,
        ImageFileCleanupService $imageFileCleanupService,
        private ImageVariantCleanupFailureControl $failureControl,
    ) {
        parent::__construct(
            $thumbStorage,
            $sampleStorage,
            $downloadStorage,
            $imageEntityService,
            $fileSystemAccessService,
            $loggingService,
            $imageFileCleanupService,
        );
    }

    public function cleanupVariants(int $batchSize): array
    {
        if ($this->failureControl->shouldFail) {
            throw new RuntimeException('simulated variant cleanup failure');
        }
        return parent::cleanupVariants($batchSize);
    }
}

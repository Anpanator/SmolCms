<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageVariantCleanupService;
use Throwable;

final readonly class CleanupImageVariantsExecutor implements CliCommandExecutor
{
    private const int DEFAULT_BATCH_SIZE = 100;

    public function __construct(
        private ImageVariantCleanupService $imageVariantCleanupService,
        private string $lockFilePath,
        private LoggingService $loggingService,
        private FileSystemAccessService $fileSystemAccessService,
    ) {
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::CLEANUP_IMAGE_VARIANTS;
    }

    public function helptext(): string
    {
        return 'Delete stale temporary and unreferenced image variant files. '
            . 'Usage: --cleanup-image-variants [batch-size]';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $batchSize = CliArgumentParser::optionalPositiveInteger($arguments, self::DEFAULT_BATCH_SIZE);
        if ($batchSize === null) {
            echo CliArgumentParser::batchSizeUsageMessage(
                '--cleanup-image-variants',
                self::DEFAULT_BATCH_SIZE,
            );
            return;
        }

        // Non-blocking exclusive lock shared with --worker and --process-images.
        $lock = $this->fileSystemAccessService->acquireLock($this->lockFilePath);
        if ($lock === null) {
            return;
        }

        try {
            $result = $this->imageVariantCleanupService->cleanupVariants($batchSize);
        } catch (Throwable $exception) {
            $this->loggingService->log(
                LogLevel::ERROR,
                sprintf('Image variant cleanup failed with %s: %s', $exception::class, $exception->getMessage())
            );
            throw $exception;
        } finally {
            // The lock file is a mutex, not state. Unlinking it while another
            // process may already hold an open descriptor breaks mutual
            // exclusion, so only release the advisory lock.
            $lock->release();
        }

        $message = sprintf(
            'Cleaned up %d image variant file(s) (%d cleanup candidate(s) processed).',
            $result['deleted'],
            $result['candidates'],
        );
        $this->loggingService->log(LogLevel::INFO, 'Image variant cleanup: ' . $message);
        echo $message . "\n";
    }
}

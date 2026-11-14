<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use Closure;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\Image\ImageProcessingService;
use Throwable;

/**
 * Long-running image worker. Unlike the old shell loop this bootstraps the
 * service graph and opens the database connection once, then processes batches
 * until the process is terminated. It honours the same non-blocking lock as
 * --process-images, so an operator-triggered batch and the worker never overlap.
 */
final class WorkerExecutor implements CliCommandExecutor
{
    private const int DEFAULT_BATCH_SIZE = 100;
    private const int IDLE_SLEEP_SECONDS = 1;

    private Closure $sleeper;
    private int $maximumIterations = PHP_INT_MAX;

    public function __construct(
        private readonly ImageProcessingService $imageProcessingService,
        private readonly string $lockFilePath,
        private readonly LoggingService $loggingService,
    ) {
        $this->sleeper = static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** Bounds the loop for tests; the production worker runs until terminated. */
    public function setMaximumIterations(int $maximumIterations): void
    {
        $this->maximumIterations = max(0, $maximumIterations);
    }

    /** Replaces sleeping in tests so worker tests do not wait. */
    public function setSleeper(Closure $sleeper): void
    {
        $this->sleeper = $sleeper;
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::WORKER;
    }

    public function helptext(): string
    {
        return 'Run the long-lived image worker. Usage: --worker [batch-size]';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $batchSize = $this->parseBatchSize($arguments);
        if ($batchSize === null) {
            echo "Usage: --worker [batch-size]\n";
            echo 'Batch size must be a positive integer; default is ' . self::DEFAULT_BATCH_SIZE . ".\n";
            return;
        }

        $lock = false;
        for ($attempt = 0; $attempt < $this->maximumIterations; $attempt++) {
            $lock = fopen($this->lockFilePath, 'c');
            if ($lock === false) {
                echo "Could not open image processing lock file: {$this->lockFilePath}\n";
                return;
            }
            if (flock($lock, LOCK_EX | LOCK_NB)) {
                break;
            }
            fclose($lock);
            $lock = false;
            ($this->sleeper)(self::IDLE_SLEEP_SECONDS);
        }

        if ($lock === false) {
            // A bounded test run gives up while another worker still holds the
            // lock. The production worker (PHP_INT_MAX attempts) keeps polling.
            return;
        }

        try {
            for ($iteration = 0; $iteration < $this->maximumIterations; $iteration++) {
                try {
                    $processed = $this->imageProcessingService->processBatch($batchSize);
                } catch (Throwable $exception) {
                    $processed = 0;
                    $this->loggingService->log(
                        LogLevel::ERROR,
                        sprintf(
                            'Image processing worker failed with %s: %s',
                            $exception::class,
                            $exception->getMessage()
                        )
                    );
                }

                if ($processed === 0) {
                    ($this->sleeper)(self::IDLE_SLEEP_SECONDS);
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function parseBatchSize(array $arguments): ?int
    {
        $raw = $arguments[0] ?? null;
        if ($raw === null) {
            return self::DEFAULT_BATCH_SIZE;
        }
        // Accept only plain positive integer literals ("0" and anything else is invalid).
        if (!is_string($raw) || !ctype_digit($raw) || (int)$raw < 1) {
            return null;
        }
        return (int)$raw;
    }
}

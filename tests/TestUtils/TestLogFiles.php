<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

/**
 * Owns the per-run scratch directory for log files written by tests.
 *
 * Tests must not append to the production log files from config.php. The
 * functional harness points LoggingService at these paths, and tests that
 * assert log content read them instead of INFO_LOG_FILE_PATH or
 * ERROR_LOG_FILE_PATH.
 */
final class TestLogFiles
{
    private const string DIRECTORY_NAME = 'test-logs';

    private static ?string $runDirectory = null;
    private static bool $shutdownRegistered = false;

    private function __construct()
    {
    }

    public static function getRunDirectory(): string
    {
        if (self::$runDirectory === null) {
            $runDirectory = ROOT_DIR
                . '/private/init/'
                . self::DIRECTORY_NAME
                . '/'
                . getmypid()
                . '-'
                . bin2hex(random_bytes(8));
            if (!is_dir($runDirectory) && !mkdir($runDirectory, 0777, true) && !is_dir($runDirectory)) {
                throw new RuntimeException("Could not create the test log directory: $runDirectory");
            }
            self::$runDirectory = $runDirectory;
        }

        if (!self::$shutdownRegistered) {
            register_shutdown_function([self::class, 'cleanup']);
            self::$shutdownRegistered = true;
        }

        return self::$runDirectory;
    }

    public static function getInfoLogFilePath(): string
    {
        return self::getRunDirectory() . '/info.log';
    }

    public static function getErrorLogFilePath(): string
    {
        return self::getRunDirectory() . '/error.log';
    }

    /** Returns a unique log path inside the run directory for a focused test. */
    public static function createLogFilePath(string $prefix): string
    {
        return self::getRunDirectory() . '/' . $prefix . '-' . bin2hex(random_bytes(8)) . '.log';
    }

    /** Creates a unique scratch directory inside the run directory for repository-local test files. */
    public static function createScratchDirectory(string $prefix): string
    {
        $directory = self::getRunDirectory() . '/' . $prefix . '-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException("Could not create the test scratch directory: $directory");
        }
        return $directory;
    }

    /** Creates or empties both scratch logs so entries cannot leak between tests. */
    public static function resetLogFiles(): void
    {
        foreach ([self::getInfoLogFilePath(), self::getErrorLogFilePath()] as $logFilePath) {
            if (file_put_contents($logFilePath, '') === false) {
                throw new RuntimeException("Could not reset the test log file: $logFilePath");
            }
        }
    }

    /**
     * Splits log file contents into lines, requiring the trailing newline that
     * LoggingService writes for every record.
     *
     * @return list<string>
     */
    public static function readLogLines(string $log): array
    {
        Assert::assertStringEndsWith(PHP_EOL, $log);
        return $log
            |> substr(?, 0, -strlen(PHP_EOL))
            |> explode(PHP_EOL, ?);
    }

    /** Best-effort cleanup that runs when the test process exits. */
    public static function cleanup(): void
    {
        $runDirectory = self::$runDirectory;
        self::$runDirectory = null;
        if ($runDirectory === null || !is_dir($runDirectory)) {
            return;
        }

        // Cleanup failures must not add warnings to the shutdown output or mask
        // a test failure. Leftovers stay under the ignored test-log root.
        set_error_handler(static fn(): bool => true);
        try {
            FileSystemTestUtils::removeDirectoryRecursive($runDirectory);
            $parentDirectory = dirname($runDirectory);
            $parentEntries = scandir($parentDirectory);
            if ($parentEntries !== false && count($parentEntries) === 2) {
                rmdir($parentDirectory);
            }
        } catch (Throwable) {
            // Best effort only.
        } finally {
            restore_error_handler();
        }
    }
}

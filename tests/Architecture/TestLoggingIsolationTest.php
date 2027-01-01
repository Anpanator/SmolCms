<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\TestLogFiles;

class TestLoggingIsolationTest extends FunctionalTestCase
{
    #[Autowire]
    private LoggingService $loggingService;

    public function testFunctionalHarnessWritesLogsToTheScratchFiles(): void
    {
        $infoMarker = 'scratch info marker ' . bin2hex(random_bytes(4));
        $errorMarker = 'scratch error marker ' . bin2hex(random_bytes(4));

        $this->loggingService->log(LogLevel::INFO, $infoMarker);
        $this->loggingService->log(LogLevel::ERROR, $errorMarker);

        $infoLog = file_get_contents(TestLogFiles::getInfoLogFilePath());
        self::assertIsString($infoLog);
        self::assertStringContainsString($infoMarker, $infoLog);
        self::assertStringNotContainsString($errorMarker, $infoLog);

        $errorLog = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($errorLog);
        self::assertStringContainsString($errorMarker, $errorLog);
        self::assertStringNotContainsString($infoMarker, $errorLog);
    }

    public function testAdditionalServiceGraphConfigurationLogsToScratchFiles(): void
    {
        $productionLogsBefore = self::productionLogSnapshot();
        $builder = new ServiceBuilder(self::createTestServiceConfiguration(), new ServiceRegistry());
        $loggingService = $builder->getService(LoggingService::class);
        self::assertInstanceOf(LoggingService::class, $loggingService);
        $infoMarker = 'additional graph info marker ' . bin2hex(random_bytes(4));
        $errorMarker = 'additional graph error marker ' . bin2hex(random_bytes(4));

        $loggingService->log(LogLevel::INFO, $infoMarker);
        $loggingService->log(LogLevel::ERROR, $errorMarker);

        $infoLog = file_get_contents(TestLogFiles::getInfoLogFilePath());
        self::assertIsString($infoLog);
        self::assertStringContainsString($infoMarker, $infoLog);
        self::assertStringNotContainsString($errorMarker, $infoLog);
        $errorLog = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($errorLog);
        self::assertStringContainsString($errorMarker, $errorLog);
        self::assertStringNotContainsString($infoMarker, $errorLog);
        self::assertSame($productionLogsBefore, self::productionLogSnapshot());
    }

    public function testApplicationRequestsLogToScratchAndLeaveProductionLogsUntouched(): void
    {
        $productionLogsBefore = self::productionLogSnapshot();
        $missingPath = '/missing-log-isolation-' . bin2hex(random_bytes(4));

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $missingPath),
            method: HttpMethod::GET,
        ));

        self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus());
        $errorLog = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($errorLog);
        self::assertStringContainsString("HTTP 404 GET $missingPath", $errorLog);
        self::assertSame($productionLogsBefore, self::productionLogSnapshot());
    }

    public function testScratchPathsAreStableAndUniqueToTheRun(): void
    {
        $runDirectory = TestLogFiles::getRunDirectory();

        self::assertSame($runDirectory, TestLogFiles::getRunDirectory());
        self::assertStringStartsWith(ROOT_DIR . '/private/init/test-logs/', $runDirectory);
        self::assertMatchesRegularExpression(
            '/^' . preg_quote(ROOT_DIR . '/private/init/test-logs/', '/') . getmypid() . '-[0-9a-f]{16}$/',
            $runDirectory,
        );

        $firstPath = TestLogFiles::createLogFilePath('isolation-probe');
        $secondPath = TestLogFiles::createLogFilePath('isolation-probe');
        self::assertNotSame($firstPath, $secondPath);
        self::assertSame($runDirectory, dirname($firstPath));
        self::assertSame($runDirectory, dirname($secondPath));
    }

    public function testScratchDirectoriesAreUniqueAndInsideTheRunDirectory(): void
    {
        $runDirectory = TestLogFiles::getRunDirectory();
        $first = TestLogFiles::createScratchDirectory('isolation-dir');
        $second = TestLogFiles::createScratchDirectory('isolation-dir');

        self::assertDirectoryExists($first);
        self::assertDirectoryExists($second);
        self::assertNotSame($first, $second);
        self::assertSame($runDirectory, dirname($first));
        self::assertSame($runDirectory, dirname($second));
        self::assertMatchesRegularExpression('/^isolation-dir-[0-9a-f]{16}$/', basename($first));
    }

    public function testResettingScratchLogsClearsEntriesWithoutTouchingProductionLogs(): void
    {
        $productionLogsBefore = self::productionLogSnapshot();
        self::assertNotFalse(file_put_contents(TestLogFiles::getInfoLogFilePath(), 'stale info entry'));
        self::assertNotFalse(file_put_contents(TestLogFiles::getErrorLogFilePath(), 'stale error entry'));

        TestLogFiles::resetLogFiles();

        self::assertSame('', file_get_contents(TestLogFiles::getInfoLogFilePath()));
        self::assertSame('', file_get_contents(TestLogFiles::getErrorLogFilePath()));
        self::assertSame($productionLogsBefore, self::productionLogSnapshot());
    }

    public function testProductionLogDefaultsStayInTheApplicationLogDirectory(): void
    {
        self::assertSame(ROOT_DIR . '/private/logs/info.log', INFO_LOG_FILE_PATH);
        self::assertSame(ROOT_DIR . '/private/logs/error.log', ERROR_LOG_FILE_PATH);
        self::assertNotSame(INFO_LOG_FILE_PATH, TestLogFiles::getInfoLogFilePath());
        self::assertNotSame(ERROR_LOG_FILE_PATH, TestLogFiles::getErrorLogFilePath());
    }

    /** @return array<string, array{exists: bool, size?: int, mtime?: int}> */
    private static function productionLogSnapshot(): array
    {
        $snapshot = [];
        foreach ([INFO_LOG_FILE_PATH, ERROR_LOG_FILE_PATH] as $path) {
            clearstatcache(true, $path);
            if (!is_file($path)) {
                $snapshot[$path] = ['exists' => false];
                continue;
            }
            $size = filesize($path);
            $modifiedTime = filemtime($path);
            self::assertNotFalse($size);
            self::assertNotFalse($modifiedTime);
            $snapshot[$path] = [
                'exists' => true,
                'size' => $size,
                'mtime' => $modifiedTime,
            ];
        }
        return $snapshot;
    }
}

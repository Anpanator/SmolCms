<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\LoggingMode;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\TestUtils\SimpleTestCase;

class LoggingServiceTest extends SimpleTestCase
{
    private string $infoLogFilePath;
    private string $errorLogFilePath;
    private LoggingService $loggingService;
    private ContextService $contextService;

    protected function setUp(): void
    {
        parent::setUp();
        $testId = bin2hex(random_bytes(8));
        $this->infoLogFilePath = ROOT_DIR . "/private/init/logging-info-{$testId}.log";
        $this->errorLogFilePath = ROOT_DIR . "/private/init/logging-error-{$testId}.log";
        $this->contextService = new ContextService();
        $this->loggingService = new LoggingService(
            $this->infoLogFilePath,
            $this->errorLogFilePath,
            $this->contextService,
        );
    }

    protected function tearDown(): void
    {
        foreach ([$this->infoLogFilePath, $this->errorLogFilePath] as $logFilePath) {
            if (is_file($logFilePath)) {
                unlink($logFilePath);
            }
        }

        parent::tearDown();
    }

    public function testLog_WritesMessagesToSeverityChannels(): void
    {
        $this->loggingService->log(LogLevel::INFO, 'Informational message');
        $this->loggingService->log(LogLevel::ERROR, 'Error message');

        $infoLog = file_get_contents($this->infoLogFilePath);
        $errorLog = file_get_contents($this->errorLogFilePath);

        self::assertIsString($infoLog);
        self::assertIsString($errorLog);
        self::assertMatchesRegularExpression(
            '/^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]]+\] \[INFO\] request_id=- Informational message$/m',
            $infoLog,
        );
        self::assertMatchesRegularExpression(
            '/^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]]+\] \[ERROR\] request_id=- Error message$/m',
            $errorLog,
        );
        self::assertStringEndsWith(PHP_EOL, $infoLog);
        self::assertStringEndsWith(PHP_EOL, $errorLog);
    }

    public function testLog_StampsEveryLineWithTheRequestCorrelationId(): void
    {
        $this->contextService->setContext(ContextKey::REQUEST_ID, 'request-abc-123');

        $this->loggingService->log(LogLevel::INFO, "first line\nsecond line");

        $infoLog = file_get_contents($this->infoLogFilePath);
        self::assertIsString($infoLog);
        self::assertMatchesRegularExpression(
            '/^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]]+\] \[INFO\] request_id=request-abc-123 first line$/m',
            $infoLog,
        );
        self::assertMatchesRegularExpression(
            '/^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]]+\] \[INFO\] request_id=request-abc-123 second line$/m',
            $infoLog,
        );
    }

    public function testLog_UsesTheSelectedPhpErrorLogMode(): void
    {
        $this->loggingService->log(LogLevel::INFO, 'Configured file mode', LoggingMode::FILE);

        $infoLog = file_get_contents($this->infoLogFilePath);
        self::assertIsString($infoLog);
        self::assertStringContainsString('Configured file mode', $infoLog);
    }

    public function testLog_SystemModeUsesConfiguredPhpErrorLog(): void
    {
        $originalErrorLog = ini_get('error_log');
        self::assertIsString($originalErrorLog);
        self::assertNotFalse(ini_set('error_log', $this->infoLogFilePath));

        try {
            $this->loggingService->log(LogLevel::INFO, 'System mode message', LoggingMode::SYSTEM);

            $infoLog = file_get_contents($this->infoLogFilePath);
            self::assertIsString($infoLog);
            self::assertStringContainsString('[INFO] request_id=- System mode message', $infoLog);
        } finally {
            self::assertNotFalse(ini_set('error_log', $originalErrorLog));
        }
    }

    public function testLog_SapiModeUsesSapiLogger(): void
    {
        $emitted = null;
        $this->loggingService->setErrorLogEmitter(
            static function (string $message, int $mode, ?string $destination) use (&$emitted): void {
                $emitted = ['message' => $message, 'mode' => $mode, 'destination' => $destination];
            },
        );

        $this->loggingService->log(LogLevel::INFO, 'SAPI mode message', LoggingMode::SAPI);

        self::assertIsArray($emitted);
        self::assertSame(LoggingMode::SAPI->value, $emitted['mode']);
        self::assertNull($emitted['destination']);
        self::assertMatchesRegularExpression(
            '/^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]]+\] \[INFO\] request_id=- SAPI mode message$/',
            $emitted['message'],
        );
        self::assertStringEndsWith(PHP_EOL, $emitted['message']);
    }
}

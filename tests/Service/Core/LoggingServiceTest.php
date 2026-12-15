<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\LoggingMode;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestLogFiles;

class LoggingServiceTest extends SimpleTestCase
{
    private string $infoLogFilePath;
    private string $errorLogFilePath;
    private LoggingService $loggingService;
    private ContextService $contextService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->infoLogFilePath = TestLogFiles::createLogFilePath('logging-info');
        $this->errorLogFilePath = TestLogFiles::createLogFilePath('logging-error');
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
        self::assertCount(2, $this->readLogLines($infoLog));
    }

    public function testLog_EscapesControlCharactersWithoutCreatingUnprefixedRecords(): void
    {
        $this->loggingService->log(
            LogLevel::INFO,
            "first\0line\x1B[31m red\x7F\xC2\x80\r\n[01-Jan-1999 00:00:00 UTC] [ERROR] request_id=- forged",
        );

        $infoLog = file_get_contents($this->infoLogFilePath);
        self::assertIsString($infoLog);
        self::assertStringContainsString('\x00', $infoLog);
        self::assertStringContainsString('\x1B', $infoLog);
        self::assertStringContainsString('\x7F', $infoLog);
        self::assertStringContainsString('\x80', $infoLog);
        self::assertStringNotContainsString("\0", $infoLog);
        self::assertStringNotContainsString("\x1B", $infoLog);
        self::assertStringNotContainsString("\r", $infoLog);
        self::assertStringNotContainsString("\x7F", $infoLog);
        self::assertStringNotContainsString("\xC2\x80", $infoLog);

        $lines = $this->readLogLines($infoLog);
        self::assertCount(2, $lines);
        foreach ($lines as $line) {
            self::assertMatchesRegularExpression(
                '/^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]]+\] \[INFO\] request_id=- /',
                $line,
            );
        }
        self::assertDoesNotMatchRegularExpression('/^\[01-Jan-1999/m', $infoLog);
    }

    public function testLog_KeepsValidUtf8TextReadable(): void
    {
        $this->loggingService->log(LogLevel::INFO, 'Grüße 日本語');

        $infoLog = file_get_contents($this->infoLogFilePath);
        self::assertIsString($infoLog);
        self::assertStringContainsString('Grüße 日本語', $infoLog);
    }

    public function testLog_SanitizesControlCharactersInTheRequestId(): void
    {
        $this->contextService->setContext(ContextKey::REQUEST_ID, "abc\ndef\x1B[31m");

        $this->loggingService->log(LogLevel::INFO, 'Request id message');

        $infoLog = file_get_contents($this->infoLogFilePath);
        self::assertIsString($infoLog);
        self::assertStringContainsString('request_id=abc\x0Adef\x1B[31m', $infoLog);
        self::assertCount(1, $this->readLogLines($infoLog));
    }

    public function testLog_TruncatesOverlongLinesAndMessageLineCounts(): void
    {
        $this->loggingService->log(LogLevel::INFO, str_repeat('a', 10000));
        $longLineLog = file_get_contents($this->infoLogFilePath);
        self::assertIsString($longLineLog);
        self::assertStringContainsString('... [truncated]', $longLineLog);
        self::assertCount(1, $this->readLogLines($longLineLog));
        self::assertLessThan(9000, $longLineLog |> trim(...) |> strlen(...));

        file_put_contents($this->infoLogFilePath, '');
        $this->loggingService->log(
            LogLevel::INFO,
            250 |> array_fill(0, ?, 'line') |> implode("\n", ?),
        );

        $manyLinesLog = file_get_contents($this->infoLogFilePath);
        self::assertIsString($manyLinesLog);
        $lines = $this->readLogLines($manyLinesLog);
        self::assertCount(201, $lines);
        self::assertStringContainsString('Log message truncated after 200 of 250 lines.', $manyLinesLog);
        foreach ($lines as $line) {
            self::assertMatchesRegularExpression(
                '/^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]]+\] \[INFO\] request_id=- /',
                $line,
            );
        }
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

    /** @return list<string> */
    private function readLogLines(string $log): array
    {
        self::assertStringEndsWith(PHP_EOL, $log);
        return $log
            |> substr(?, 0, -strlen(PHP_EOL))
            |> explode(PHP_EOL, ?);
    }
}

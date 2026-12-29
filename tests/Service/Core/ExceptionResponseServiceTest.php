<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Exception\BadRequestException;
use SmolCms\Exception\ClientVersionMismatchException;
use SmolCms\Exception\DuplicateImageException;
use SmolCms\Exception\FileAccessException;
use SmolCms\Exception\HttpException;
use SmolCms\Exception\PayloadTooLargeException;
use SmolCms\Exception\TagmeRemovalBlockedException;
use SmolCms\Exception\UserUpdateForbiddenException;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\ExceptionResponseService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestLogFiles;
use Throwable;

class ExceptionResponseServiceTest extends SimpleTestCase
{
    #[Mock(LoggingService::class)]
    private LoggingService|MockObject $loggingService;

    private ExceptionResponseService $exceptionResponseService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exceptionResponseService = new ExceptionResponseService($this->loggingService);
    }

    public static function httpExceptionProvider(): array
    {
        return [
            'bad request' => [new BadRequestException('Invalid request'), HttpStatus::BAD_REQUEST, LogLevel::INFO],
            'unauthorized' => [
                new ExceptionResponseServiceTestHttpException('Not authenticated', HttpStatus::UNAUTHORIZED),
                HttpStatus::UNAUTHORIZED,
                LogLevel::INFO,
            ],
            'forbidden' => [
                new UserUpdateForbiddenException('Forbidden update'),
                HttpStatus::FORBIDDEN,
                LogLevel::INFO,
            ],
            'not found' => [new FileAccessException('File missing'), HttpStatus::NOT_FOUND, LogLevel::WARNING],
            'method not allowed' => [
                new ExceptionResponseServiceTestHttpException('Method not allowed', HttpStatus::METHOD_NOT_ALLOWED),
                HttpStatus::METHOD_NOT_ALLOWED,
                LogLevel::WARNING,
            ],
            'conflict' => [new DuplicateImageException('Duplicate image'), HttpStatus::CONFLICT, LogLevel::INFO],
            'payload too large' => [
                new PayloadTooLargeException('Body too large'),
                HttpStatus::PAYLOAD_TOO_LARGE,
                LogLevel::INFO,
            ],
            'unsupported media type' => [
                new ExceptionResponseServiceTestHttpException('Unsupported media type', HttpStatus::UNSUPPORTED_MEDIA_TYPE),
                HttpStatus::UNSUPPORTED_MEDIA_TYPE,
                LogLevel::INFO,
            ],
            'upgrade required' => [
                new ClientVersionMismatchException(),
                HttpStatus::UPGRADE_REQUIRED,
                LogLevel::INFO,
            ],
            'too many requests' => [
                new ExceptionResponseServiceTestHttpException('Too many requests', HttpStatus::TOO_MANY_REQUESTS),
                HttpStatus::TOO_MANY_REQUESTS,
                LogLevel::INFO,
            ],
            'tagme blocked' => [
                new TagmeRemovalBlockedException('Tagme removal blocked'),
                HttpStatus::CONFLICT,
                LogLevel::INFO,
            ],
        ];
    }

    #[DataProvider('httpExceptionProvider')]
    public function testHttpExceptionsMapToTheirStatusAndLogOneLineWithoutATrace(
        HttpException $exception,
        HttpStatus $expectedStatus,
        LogLevel $expectedLevel,
    ): void {
        self::assertInstanceOf(Throwable::class, $exception);
        $this->loggingService
            ->expects(self::once())
            ->method('log')
            ->with(
                $expectedLevel,
                self::callback(static function (string $message) use ($exception, $expectedStatus): bool {
                    return str_contains($message, $exception::class)
                        && str_contains($message, $exception->getMessage())
                        && str_contains($message, 'HTTP ' . $expectedStatus->value)
                        && !str_contains($message, 'Trace:')
                        && !str_contains($message, PHP_EOL);
                }),
            )
            ->seal();

        $response = $this->exceptionResponseService->createResponseFromException($exception);

        self::assertSame($expectedStatus, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testClientExceptionMessageLineBreaksAreCollapsedIntoOneLogLine(): void
    {
        $exception = new BadRequestException("Invalid request\r\nTrace: forged");
        $this->loggingService
            ->expects(self::once())
            ->method('log')
            ->with(
                LogLevel::INFO,
                self::callback(static function (string $message): bool {
                    return str_contains($message, 'Invalid request Trace: forged')
                        && !str_contains($message, PHP_EOL)
                        && !str_contains($message, 'Trace: #0');
                }),
            )
            ->seal();

        $this->exceptionResponseService->createResponseFromException($exception);
    }

    public function testUnknownExceptionLogsErrorAndReturnsInternalServerErrorWithATrace(): void
    {
        $exception = new RuntimeException('Unexpected failure');
        $this->loggingService
            ->expects(self::once())
            ->method('log')
            ->with(
                LogLevel::ERROR,
                self::callback(static function (string $message) use ($exception): bool {
                    return str_contains($message, RuntimeException::class)
                        && str_contains($message, 'Unexpected failure')
                        && str_contains($message, 'HTTP 500')
                        && str_contains($message, PHP_EOL . 'Trace:');
                }),
            )
            ->seal();

        $response = $this->exceptionResponseService->createResponseFromException($exception);

        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testResponseNeverContainsTheTraceEvenWhenDisplayErrorsIsEnabled(): void
    {
        $previousDisplayErrors = ini_set('display_errors', '1');
        $exception = new RuntimeException('Unexpected failure');
        $this->loggingService
            ->expects(self::once())
            ->method('log')
            ->seal();

        try {
            $response = $this->exceptionResponseService->createResponseFromException($exception);
        } finally {
            if ($previousDisplayErrors !== false) {
                ini_set('display_errors', $previousDisplayErrors);
            }
        }

        self::assertNull($response->getContent());
        self::assertStringNotContainsString('Trace:', (string)$response->getContent());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testClientExceptionWritesExactlyOneInfoLogLineWithoutATrace(): void
    {
        [$loggingService, $infoLogPath, $errorLogPath] = $this->createRealLoggingService();
        try {
            $service = new ExceptionResponseService($loggingService);
            $exception = new BadRequestException(
                'Validation failed for request in ExampleController::postAction: '
                . '2 validation errors: loginName: Value cannot be null; password: Value is too short',
            );

            $response = $service->createResponseFromException($exception);

            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
            $infoLog = file_get_contents($infoLogPath);
            self::assertIsString($infoLog);
            $lines = $this->readLogLines($infoLog);
            self::assertCount(1, $lines);
            self::assertStringContainsString('[INFO]', $lines[0]);
            self::assertStringContainsString('HTTP 400', $lines[0]);
            self::assertStringContainsString($exception::class, $lines[0]);
            self::assertStringNotContainsString('Trace:', $lines[0]);
            self::assertFileDoesNotExistOrIsEmpty($errorLogPath);
        } finally {
            $this->removeLogFiles($infoLogPath, $errorLogPath);
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testClientExceptionControlCharactersCannotForgeLogRecords(): void
    {
        [$loggingService, $infoLogPath, $errorLogPath] = $this->createRealLoggingService();
        try {
            $service = new ExceptionResponseService($loggingService);
            $exception = new BadRequestException(
                "bad\0value\x1B[31m\r\n[01-Jan-1999 00:00:00 UTC] [ERROR] request_id=- forged",
            );

            $service->createResponseFromException($exception);

            $infoLog = file_get_contents($infoLogPath);
            self::assertIsString($infoLog);
            $lines = $this->readLogLines($infoLog);
            self::assertCount(1, $lines);
            self::assertStringContainsString('\x00', $lines[0]);
            self::assertStringContainsString('\x1B', $lines[0]);
            self::assertStringNotContainsString("\0", $infoLog);
            self::assertStringNotContainsString("\x1B", $infoLog);
            self::assertStringNotContainsString("\r", $infoLog);
            self::assertDoesNotMatchRegularExpression('/^\[01-Jan-1999/m', $infoLog);
            self::assertFileDoesNotExistOrIsEmpty($errorLogPath);
        } finally {
            $this->removeLogFiles($infoLogPath, $errorLogPath);
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testServerExceptionWritesAnErrorLogWithAReadableSanitizedTrace(): void
    {
        [$loggingService, $infoLogPath, $errorLogPath] = $this->createRealLoggingService();
        try {
            $service = new ExceptionResponseService($loggingService);
            $exception = new RuntimeException("Unexpected\0failure\x1B[31m");

            $response = $service->createResponseFromException($exception);

            self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
            self::assertFileDoesNotExistOrIsEmpty($infoLogPath);
            $errorLog = file_get_contents($errorLogPath);
            self::assertIsString($errorLog);
            $lines = $this->readLogLines($errorLog);
            self::assertGreaterThan(1, count($lines));
            self::assertStringContainsString('[ERROR]', $lines[0]);
            self::assertStringContainsString('HTTP 500', $lines[0]);
            self::assertStringContainsString(RuntimeException::class, $lines[0]);
            self::assertStringContainsString('\x00', $lines[0]);
            self::assertStringContainsString('\x1B', $lines[0]);
            self::assertStringContainsString('Trace: #0', $errorLog);
            self::assertStringNotContainsString("\0", $errorLog);
            self::assertStringNotContainsString("\x1B", $errorLog);
            foreach ($lines as $line) {
                self::assertMatchesRegularExpression(
                    '/^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]]+\] \[ERROR\] request_id=- /',
                    $line,
                );
            }
        } finally {
            $this->removeLogFiles($infoLogPath, $errorLogPath);
        }
    }

    /** @return array{LoggingService, string, string} */
    private function createRealLoggingService(): array
    {
        $infoLogPath = TestLogFiles::createLogFilePath('exception-logging-info');
        $errorLogPath = TestLogFiles::createLogFilePath('exception-logging-error');
        return [
            new LoggingService($infoLogPath, $errorLogPath, new ContextService()),
            $infoLogPath,
            $errorLogPath,
        ];
    }

    /** @return list<string> */
    private function readLogLines(string $log): array
    {
        self::assertStringEndsWith(PHP_EOL, $log);
        return $log
            |> substr(?, 0, -strlen(PHP_EOL))
            |> explode(PHP_EOL, ?);
    }

    private function assertFileDoesNotExistOrIsEmpty(string $path): void
    {
        self::assertTrue(!is_file($path) || filesize($path) === 0, "Expected {$path} to be absent or empty.");
    }

    private function removeLogFiles(string ...$paths): void
    {
        foreach ($paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

final class ExceptionResponseServiceTestHttpException extends RuntimeException implements HttpException
{
    public function __construct(string $message, private readonly HttpStatus $status)
    {
        parent::__construct($message);
    }

    public function getStatus(): HttpStatus
    {
        return $this->status;
    }
}

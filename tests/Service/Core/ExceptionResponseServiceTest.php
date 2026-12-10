<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Exception\BadRequestException;
use SmolCms\Exception\DuplicateImageException;
use SmolCms\Exception\FileAccessException;
use SmolCms\Exception\HttpException;
use SmolCms\Exception\PayloadTooLargeException;
use SmolCms\Exception\TagmeRemovalBlockedException;
use SmolCms\Exception\UserUpdateForbiddenException;
use SmolCms\Service\Core\ExceptionResponseService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;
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
            'forbidden' => [
                new UserUpdateForbiddenException('Forbidden update'),
                HttpStatus::FORBIDDEN,
                LogLevel::INFO,
            ],
            'not found' => [new FileAccessException('File missing'), HttpStatus::NOT_FOUND, LogLevel::WARNING],
            'conflict' => [new DuplicateImageException('Duplicate image'), HttpStatus::CONFLICT, LogLevel::INFO],
            'payload too large' => [
                new PayloadTooLargeException('Body too large'),
                HttpStatus::PAYLOAD_TOO_LARGE,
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
    public function testHttpExceptionsMapToTheirStatusAndLogWithClassAndTrace(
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
                self::callback(static function (string $message) use ($exception): bool {
                    return str_contains($message, $exception::class)
                        && str_contains($message, $exception->getMessage())
                        && str_contains($message, 'Trace:');
                }),
            )
            ->seal();

        $response = $this->exceptionResponseService->createResponseFromException($exception);

        self::assertSame($expectedStatus, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testUnknownExceptionLogsErrorAndReturnsInternalServerError(): void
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
                        && str_contains($message, 'Trace:');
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
}

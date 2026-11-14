<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;


use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Response\Response;
use SmolCms\Exception\HttpException;
use Throwable;

class ExceptionResponseService
{
    public function __construct(private LoggingService $loggingService)
    {
    }

    public function createResponseFromException(Throwable $e): Response
    {
        $status = $e instanceof HttpException
            ? $e->getStatus()
            : HttpStatus::INTERNAL_SERVER_ERROR;

        $level = match (true) {
            $status->value >= 500 => LogLevel::ERROR,
            $status === HttpStatus::NOT_FOUND,
            $status === HttpStatus::METHOD_NOT_ALLOWED => LogLevel::WARNING,
            default => LogLevel::INFO,
        };
        $this->loggingService->log($level, $this->formatLogMessage($e));

        // Framework error responses never expose exception messages or traces.
        return new Response($status);
    }

    private function formatLogMessage(Throwable $e): string
    {
        return sprintf(
            '%s: %s' . PHP_EOL . 'Trace: %s',
            $e::class,
            $e->getMessage(),
            $e->getTraceAsString(),
        );
    }
}

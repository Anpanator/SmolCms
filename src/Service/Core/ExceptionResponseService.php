<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;


use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Request\Request;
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

        $this->loggingService->log($this->levelForStatus($status), $this->formatLogMessage($e, $status));

        // Framework error responses never expose exception messages or traces.
        return new Response($status);
    }

    /**
     * Logs error responses that do not originate from an exception (for example
     * an unmatched route or a controller returning 401/404 directly).
     */
    public function logResponse(Response $response, Request $request): void
    {
        $status = $response->getStatus();
        if ($status->value < 400) {
            return;
        }
        $path = str_replace(["\r\n", "\r", "\n"], ' ', $request->url->path ?: '/');
        $this->loggingService->log(
            $this->levelForStatus($status),
            sprintf('HTTP %d %s %s', $status->value, $request->method->value, $path),
        );
    }

    private function levelForStatus(HttpStatus $status): LogLevel
    {
        return match (true) {
            $status->value >= 500 => LogLevel::ERROR,
            $status === HttpStatus::NOT_FOUND,
            $status === HttpStatus::METHOD_NOT_ALLOWED => LogLevel::WARNING,
            default => LogLevel::INFO,
        };
    }

    private function formatLogMessage(Throwable $e, HttpStatus $status): string
    {
        if ($status->value < 500) {
            // Client errors are expected, potentially attacker-controlled, and
            // therefore stay on one line without a stack trace.
            $message = str_replace(["\r\n", "\r", "\n"], ' ', $e->getMessage());
            return sprintf('HTTP %d %s: %s', $status->value, $e::class, $message);
        }

        return sprintf(
            'HTTP %d %s: %s' . PHP_EOL . 'Trace: %s',
            $status->value,
            $e::class,
            $e->getMessage(),
            $e->getTraceAsString(),
        );
    }
}

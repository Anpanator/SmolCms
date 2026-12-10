<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use Closure;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\LoggingMode;
use SmolCms\Data\Constant\LogLevel;

class LoggingService
{
    /**
     * Log timestamps intentionally use a human-readable, timezone-bearing format
     * that differs from DateTimeFormat::SQL. Logs are read by people, while the
     * SQL format is a machine and API contract.
     */
    private const string TIMESTAMP_FORMAT = 'd-M-Y H:i:s T';

    private ?Closure $errorLogEmitter = null;

    public function __construct(
        private string $infoLogFilePath,
        private string $errorLogFilePath,
        private ?ContextService $contextService = null,
    )
    {
    }

    /** Injects the PHP error_log backend when destination side effects need observation. */
    public function setErrorLogEmitter(Closure $errorLogEmitter): void
    {
        $this->errorLogEmitter = $errorLogEmitter;
    }

    public function log(
        LogLevel    $level,
        string      $message,
        LoggingMode $mode = LoggingMode::FILE,
    ): void
    {
        $formattedMessage = $this->formatMessage($level, $message);
        if ($mode === LoggingMode::FILE) {
            $this->emitErrorLog($formattedMessage, $mode, $this->getLogFilePath($level));
            return;
        }

        $this->emitErrorLog($formattedMessage, $mode);
    }

    private function formatMessage(LogLevel $level, string $message): string
    {
        $timestamp = date(self::TIMESTAMP_FORMAT);
        $requestId = $this->getRequestId();
        $normalizedMessage = str_replace(["\r\n", "\r"], "\n", $message);
        $formatted = '';
        foreach (explode("\n", $normalizedMessage) as $line) {
            $formatted .= sprintf(
                '[%s] [%s] request_id=%s %s',
                $timestamp,
                strtoupper($level->value),
                $requestId,
                $line,
            ) . PHP_EOL;
        }
        return $formatted;
    }

    private function getRequestId(): string
    {
        $requestId = $this->contextService?->getContext(ContextKey::REQUEST_ID);
        return is_string($requestId) && $requestId !== '' ? $requestId : '-';
    }

    private function getLogFilePath(LogLevel $level): string
    {
        return match ($level) {
            LogLevel::WARNING,
            LogLevel::ERROR,
            LogLevel::CRITICAL,
            LogLevel::ALERT,
            LogLevel::EMERGENCY => $this->errorLogFilePath,
            default => $this->infoLogFilePath,
        };
    }

    private function emitErrorLog(string $message, LoggingMode $mode, ?string $destination = null): void
    {
        if ($this->errorLogEmitter !== null) {
            ($this->errorLogEmitter)($message, $mode->value, $destination);
            return;
        }

        if ($destination !== null) {
            error_log($message, $mode->value, $destination);
            return;
        }

        error_log($message, $mode->value);
    }
}

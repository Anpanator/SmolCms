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

    /**
     * Bounds keep a single malicious message from flooding or corrupting a log
     * file. Typical stack traces stay well below these limits.
     */
    private const int MAX_REQUEST_ID_BYTES = 128;
    private const int MAX_LINE_BYTES = 8192;
    private const int MAX_MESSAGE_LINES = 200;
    private const int MAX_MESSAGE_BYTES = 65536;
    private const string TRUNCATION_SUFFIX = '... [truncated]';

    private ?Closure $errorLogEmitter = null;

    public function __construct(
        private string $infoLogFilePath,
        private string $errorLogFilePath,
        private ContextService $contextService,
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
        $requestId = $this->truncateText(
            $this->sanitizeText($this->getRequestId()),
            self::MAX_REQUEST_ID_BYTES,
        );
        $lines = $message
            |> str_replace(["\r\n", "\r"], "\n", ?)
            |> explode("\n", ?);
        $formatted = '';
        $writtenLines = 0;
        foreach ($lines as $line) {
            if ($writtenLines >= self::MAX_MESSAGE_LINES) {
                break;
            }
            $sanitizedLine = $this->truncateText($this->sanitizeText($line), self::MAX_LINE_BYTES);
            $record = $this->formatRecord($timestamp, $requestId, $level, $sanitizedLine);
            if (strlen($formatted) + strlen($record) > self::MAX_MESSAGE_BYTES) {
                break;
            }
            $formatted .= $record;
            $writtenLines++;
        }

        if ($writtenLines < count($lines)) {
            $formatted .= $this->formatRecord(
                $timestamp,
                $requestId,
                $level,
                sprintf('Log message truncated after %d of %d lines.', $writtenLines, count($lines)),
            );
        }
        return $formatted;
    }

    private function formatRecord(
        string $timestamp,
        string $requestId,
        LogLevel $level,
        string $line,
    ): string {
        return sprintf(
            '[%s] [%s] request_id=%s %s',
            $timestamp,
            strtoupper($level->value),
            $requestId,
            $line,
        ) . PHP_EOL;
    }

    /**
     * Escapes C0/C1 controls (including ANSI escapes and DEL) as visible \xHH
     * sequences. Line breaks are handled by formatMessage as record separators.
     * Invalid UTF-8 is scrubbed so the regex can safely scan code points.
     */
    private function sanitizeText(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }
        return preg_replace_callback(
            '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u',
            static fn(array $match): string => sprintf('\\x%02X', mb_ord($match[0], 'UTF-8')),
            $text,
        ) ?? $text;
    }

    private function truncateText(string $text, int $maxBytes): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }
        return mb_strcut($text, 0, $maxBytes, 'UTF-8') . self::TRUNCATION_SUFFIX;
    }

    private function getRequestId(): string
    {
        $requestId = $this->contextService->getContext(ContextKey::REQUEST_ID);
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

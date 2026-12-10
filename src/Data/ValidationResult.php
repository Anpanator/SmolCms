<?php

declare(strict_types=1);

namespace SmolCms\Data;


class ValidationResult
{
    /**
     * Keeps validation summaries to one log-friendly line even when a request
     * produces many field messages.
     */
    private const int MAX_MESSAGE_BYTES = 1000;
    private const string TRUNCATION_SUFFIX = '... [truncated]';

    /**
     * ValidationResult constructor.
     * @param bool $isValid
     * @param array $messages
     */
    public function __construct(
        private bool $isValid,
        private array $messages = [],
    ) {
    }

    /**
     * @return bool
     */
    public function isValid(): bool
    {
        return $this->isValid;
    }

    /**
     * @return array
     */
    public function getMessages(): array
    {
        return $this->messages;
    }

    /**
     * Renders a compact, single-line summary for exception messages and logs.
     */
    public function getMessagesAsString(): string
    {
        $messages = $this->flattenMessages($this->messages);
        if ($messages === []) {
            return 'Validation failed without messages.';
        }

        $summary = sprintf(
            '%d validation %s: %s',
            count($messages),
            count($messages) === 1 ? 'error' : 'errors',
            implode('; ', $messages),
        );
        $summary = str_replace(["\r\n", "\r", "\n"], ' ', $summary);
        if (strlen($summary) <= self::MAX_MESSAGE_BYTES) {
            return $summary;
        }

        return mb_strcut($summary, 0, self::MAX_MESSAGE_BYTES, 'UTF-8') . self::TRUNCATION_SUFFIX;
    }

    /**
     * Flattens nested ValidateObject messages into "property: message" entries.
     *
     * @return list<string>
     */
    private function flattenMessages(array $messages, string $prefix = ''): array
    {
        $flattened = [];
        foreach ($messages as $key => $message) {
            $path = is_string($key) && $key !== ''
                ? ($prefix === '' ? $key : $prefix . '.' . $key)
                : $prefix;
            if (is_array($message)) {
                array_push($flattened, ...$this->flattenMessages($message, $path));
                continue;
            }
            $flattened[] = $path === '' ? $this->stringifyMessage($message) : $path . ': ' . $this->stringifyMessage($message);
        }
        return $flattened;
    }

    private function stringifyMessage(mixed $message): string
    {
        if (is_string($message)) {
            return $message;
        }
        if (is_scalar($message)) {
            return var_export($message, true);
        }
        if ($message instanceof \Stringable) {
            return (string)$message;
        }
        return get_debug_type($message);
    }
}

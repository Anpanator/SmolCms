<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\Chromium;

use function array_key_exists;
use function is_array;
use function is_bool;
use function is_int;
use function is_scalar;
use function is_string;
use function max;
use function microtime;

/** A flattened CDP page session attached to a ChromiumBrowser target. */
final class CdpPage
{
    private bool $pageEnabled = false;
    private bool $closed = false;

    public function __construct(
        private ChromiumBrowser $browser,
        private string $targetId,
        private string $sessionId,
    ) {
    }

    public function browser(): ChromiumBrowser
    {
        return $this->browser;
    }

    public function targetId(): string
    {
        return $this->targetId;
    }

    public function sessionId(): string
    {
        return $this->sessionId;
    }

    /**
     * Sends a CDP command scoped to this page session.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function sendCommand(string $method, array $params = [], ?float $timeout = null): array
    {
        if ($this->closed) {
            throw new CdpException('The CDP page session is closed.');
        }
        return $this->browser->sendCommand($method, $params, $this->sessionId, $timeout);
    }

    /**
     * Evaluates JavaScript in the page and returns the decoded result value.
     *
     * Throws CdpException when JavaScript throws (Runtime.evaluate exceptionDetails).
     * With $returnByValue false the raw Runtime.RemoteObject array is returned.
     */
    public function evaluate(
        string $expression,
        bool $awaitPromise = true,
        bool $returnByValue = true,
        bool $userGesture = false,
        ?float $timeout = null,
    ): mixed {
        $response = $this->sendCommand('Runtime.evaluate', [
            'expression' => $expression,
            'awaitPromise' => $awaitPromise,
            'returnByValue' => $returnByValue,
            'userGesture' => $userGesture,
        ], $timeout);

        if (isset($response['exceptionDetails']) && is_array($response['exceptionDetails'])) {
            throw new CdpException(
                'Runtime.evaluate failed: ' . self::formatExceptionDetails($response['exceptionDetails']),
            );
        }

        $remoteObject = $response['result'] ?? null;
        if (!is_array($remoteObject)) {
            throw new CdpException('Runtime.evaluate returned no result.');
        }
        if (!$returnByValue) {
            return $remoteObject;
        }
        return $remoteObject['value'] ?? null;
    }

    /** Navigates the page and waits for Page.loadEventFired for a full navigation. */
    public function navigate(string $url, float $timeout = 10.0): void
    {
        if ($this->closed) {
            throw new CdpException('The CDP page session is closed.');
        }
        if (!$this->pageEnabled) {
            $this->sendCommand('Page.enable', [], $timeout);
            $this->pageEnabled = true;
        }

        $deadline = microtime(true) + $timeout;
        $result = $this->sendCommand('Page.navigate', ['url' => $url], $timeout);
        $errorText = $result['errorText'] ?? null;
        if (is_string($errorText) && $errorText !== '') {
            throw new CdpException('Page.navigate failed for ' . $url . ': ' . $errorText);
        }

        $loaderId = $result['loaderId'] ?? null;
        if (!is_string($loaderId) || $loaderId === '') {
            return;
        }

        $remaining = max(0.0, $deadline - microtime(true));
        $this->waitForEvent('Page.loadEventFired', null, $remaining);
    }

    /**
     * Waits for a CDP event belonging to this page session.
     *
     * @param (callable(array{method: string, params: array<string, mixed>, sessionId: ?string}): bool)|null $predicate
     * @return array{method: string, params: array<string, mixed>, sessionId: ?string}
     */
    public function waitForEvent(string $method, ?callable $predicate = null, float $timeout = 5.0): array
    {
        $sessionId = $this->sessionId;
        return $this->browser->waitForEvent(
            $method,
            static function (array $event) use ($sessionId, $predicate): bool {
                if (($event['sessionId'] ?? null) !== $sessionId) {
                    return false;
                }
                return $predicate === null || $predicate($event);
            },
            $timeout,
        );
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->browser->closePage($this);
        $this->closed = true;
    }

    /** @param array<string, mixed> $details */
    private static function formatExceptionDetails(array $details): string
    {
        $exception = $details['exception'] ?? null;
        if (is_array($exception)) {
            if (is_string($exception['description'] ?? null) && $exception['description'] !== '') {
                return $exception['description'];
            }
            if (array_key_exists('value', $exception) && is_scalar($exception['value'])) {
                return is_bool($exception['value'])
                    ? ($exception['value'] ? 'true' : 'false')
                    : (string) $exception['value'];
            }
        }
        if (is_string($details['text'] ?? null) && $details['text'] !== '') {
            $line = is_int($details['lineNumber'] ?? null) ? $details['lineNumber'] : null;
            $column = is_int($details['columnNumber'] ?? null) ? $details['columnNumber'] : null;
            if ($line !== null && $column !== null) {
                return $details['text'] . ' at ' . ($line + 1) . ':' . ($column + 1);
            }
            return $details['text'];
        }
        return 'Unknown JavaScript exception.';
    }
}

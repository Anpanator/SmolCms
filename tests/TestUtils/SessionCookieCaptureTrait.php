<?php
declare(strict_types=1);

namespace SmolCms\TestUtils;

use SmolCms\Service\Core\Session\SessionService;

/**
 * Captures cookies emitted by a SessionService through its public emitter seam
 * and restores the previous emitter even when the callback throws.
 */
trait SessionCookieCaptureTrait
{
    /** @var list<array{name: string, value: string, options: array<string, int|string|bool>}> */
    private array $capturedSessionCookies = [];

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function withCapturedSessionCookies(SessionService $sessionService, callable $callback): mixed
    {
        $previousEmitter = $sessionService->getCookieEmitter();
        $capturedCookies = [];
        $this->capturedSessionCookies = [];
        $sessionService->setCookieEmitter(
            static function (string $name, string $value, array $options) use (&$capturedCookies): void {
                $capturedCookies[] = ['name' => $name, 'value' => $value, 'options' => $options];
            },
        );
        try {
            return $callback();
        } finally {
            $sessionService->setCookieEmitter($previousEmitter);
            $this->capturedSessionCookies = $capturedCookies;
        }
    }

    /** @return list<array{name: string, value: string, options: array<string, int|string|bool>}> */
    protected function capturedSessionCookies(): array
    {
        return $this->capturedSessionCookies;
    }
}

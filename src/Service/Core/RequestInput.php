<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

/**
 * Single snapshot boundary for raw HTTP request input.
 *
 * PHP exposes request input through superglobals. Production code reads those
 * superglobals only here, once per request, so startup actions, session
 * handling, scheme resolution, and request construction all observe the same
 * values. Cookies rejected or destroyed during the request are removed from
 * this snapshot instead of mutating PHP's cookie superglobal.
 */
final class RequestInput
{
    /** @var array<string, mixed> */
    private array $server;

    /** @var array<string, mixed> */
    private array $cookies;

    /** @var array<string, mixed> */
    private array $queryParameters;

    /** @var array<string, mixed> */
    private array $postParameters;

    /** @var array<string, mixed> */
    private array $files;

    /**
     * @param array<string, mixed>|null $server Defaults to $_SERVER.
     * @param array<string, mixed>|null $cookies Defaults to $_COOKIE.
     * @param array<string, mixed>|null $queryParameters Defaults to $_GET.
     * @param array<string, mixed>|null $postParameters Defaults to $_POST.
     * @param array<string, mixed>|null $files Defaults to $_FILES.
     */
    public function __construct(
        ?array $server = null,
        ?array $cookies = null,
        ?array $queryParameters = null,
        ?array $postParameters = null,
        ?array $files = null,
    ) {
        $this->server = $server ?? $_SERVER;
        $this->cookies = $cookies ?? $_COOKIE;
        $this->queryParameters = $queryParameters ?? $_GET;
        $this->postParameters = $postParameters ?? $_POST;
        $this->files = $files ?? $_FILES;
    }

    /** @return array<string, mixed> */
    public function getServer(): array
    {
        return $this->server;
    }

    /** @return array<string, mixed> */
    public function getCookies(): array
    {
        return $this->cookies;
    }

    public function getCookie(string $name): mixed
    {
        return $this->cookies[$name] ?? null;
    }

    public function hasCookie(string $name): bool
    {
        return isset($this->cookies[$name]);
    }

    /**
     * Replaces the snapshot for a simulated request. Production only removes
     * consumed cookies; tests use this seam to model the next request without
     * mutating PHP superglobals.
     *
     * @param array<string, mixed> $cookies
     */
    public function setCookies(array $cookies): void
    {
        $this->cookies = $cookies;
    }

    public function setCookie(string $name, mixed $value): void
    {
        $this->cookies[$name] = $value;
    }

    public function removeCookie(string $name): void
    {
        unset($this->cookies[$name]);
    }

    /** @return array<string, mixed> */
    public function getQueryParameters(): array
    {
        return $this->queryParameters;
    }

    /** @return array<string, mixed> */
    public function getPostParameters(): array
    {
        return $this->postParameters;
    }

    /** @return array<string, mixed> */
    public function getFiles(): array
    {
        return $this->files;
    }

    /**
     * Replaces the full snapshot. Production resolves one instance per
     * request; the functional test harness uses this to model a request
     * through the same boundary.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $cookies
     * @param array<string, mixed> $queryParameters
     * @param array<string, mixed> $postParameters
     * @param array<string, mixed> $files
     */
    public function replace(
        array $server,
        array $cookies = [],
        array $queryParameters = [],
        array $postParameters = [],
        array $files = [],
    ): void {
        $this->server = $server;
        $this->cookies = $cookies;
        $this->queryParameters = $queryParameters;
        $this->postParameters = $postParameters;
        $this->files = $files;
    }
}

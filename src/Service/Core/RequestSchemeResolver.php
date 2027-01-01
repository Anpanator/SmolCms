<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

/**
 * Resolves the public request scheme from the web server variables.
 *
 * TLS is normally terminated by a reverse proxy, so X-Forwarded-Proto is
 * consulted only when REMOTE_ADDR belongs to TRUSTED_PROXIES. Its right-most
 * comma-separated value is authoritative: the nearest trusted proxy appends
 * that value, while earlier entries are client-controlled. A missing,
 * malformed, non-http(s), or untrusted forwarded value falls back to the
 * actual connection hints (HTTPS and SERVER_PORT). This keeps a direct request
 * that spoofs the header on plain HTTP from forcing the Secure cookie flag or
 * HSTS.
 *
 * RequestFactory, SessionService, and SetSecurityHeadersStartupAction share
 * this resolver and its request input snapshot (and one container instance),
 * so the request URL, session cookie, and security headers always agree on
 * the scheme.
 */
final readonly class RequestSchemeResolver
{
    private const array HTTPS_VALUES = ['on', '1', 'true'];
    private const array FORWARDED_SCHEMES = ['http', 'https'];

    private TrustedProxyMatcher $trustedProxyMatcher;
    private RequestInput $requestInput;

    /**
     * @param TrustedProxyMatcher|null $trustedProxyMatcher Defaults to the
     *        configured TRUSTED_PROXIES list.
     * @param RequestInput|null $requestInput Defaults to a new snapshot; the
     *        container injects the shared instance.
     */
    public function __construct(
        ?TrustedProxyMatcher $trustedProxyMatcher = null,
        ?RequestInput $requestInput = null,
    ) {
        $this->trustedProxyMatcher = $trustedProxyMatcher ?? new TrustedProxyMatcher(
            defined('TRUSTED_PROXIES') ? constant('TRUSTED_PROXIES') : [],
        );
        $this->requestInput = $requestInput ?? new RequestInput();
    }

    /**
     * @param array<string, mixed>|null $server Defaults to the shared request
     *                                          input snapshot; tests can pass
     *                                          an explicit server array.
     */
    public function isHttps(?array $server = null): bool
    {
        $server ??= $this->requestInput->getServer();

        $forwardedScheme = $this->forwardedScheme($server);
        if ($forwardedScheme !== null) {
            return $forwardedScheme === 'https';
        }

        $https = $server['HTTPS'] ?? null;
        if (is_string($https)
            && ($https |> strtolower(...) |> in_array(?, self::HTTPS_VALUES, true))) {
            return true;
        }

        $serverPort = $server['SERVER_PORT'] ?? null;
        return $serverPort === '443' || $serverPort === 443;
    }

    /**
     * @param array<string, mixed> $server
     */
    private function forwardedScheme(array $server): ?string
    {
        $remoteAddress = $server['REMOTE_ADDR'] ?? null;
        if (!is_string($remoteAddress) || !$this->trustedProxyMatcher->isTrusted($remoteAddress)) {
            return null;
        }

        $forwardedProto = $server['HTTP_X_FORWARDED_PROTO'] ?? null;
        if (!is_string($forwardedProto)) {
            return null;
        }

        $entries = explode(',', $forwardedProto);
        $scheme = $entries[array_key_last($entries)]
            |> trim(...)
            |> strtolower(...);
        return in_array($scheme, self::FORWARDED_SCHEMES, true) ? $scheme : null;
    }

    /**
     * @param array<string, mixed>|null $server Defaults to the shared request
     *                                          input snapshot.
     */
    public function getScheme(?array $server = null): string
    {
        return $this->isHttps($server) ? 'https' : 'http';
    }
}

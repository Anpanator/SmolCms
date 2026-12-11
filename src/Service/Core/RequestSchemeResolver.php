<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

/**
 * Resolves the public request scheme from the web server variables. TLS is
 * normally terminated by a reverse proxy, so the first X-Forwarded-Proto value
 * wins over the plain HTTP hop to PHP-FPM.
 *
 * The forwarded header is currently trusted from any peer, matching the
 * behaviour that RequestFactory, SessionService, and the security-header
 * action had before this resolver existed. Deployments must therefore keep
 * PHP-FPM behind the proxy rather than reachable directly by clients.
 * TRUSTED_PROXIES currently governs only the client-address resolution in
 * ClientAddressResolver; SMC-18 owns applying the same trust boundary to this
 * scheme resolver.
 *
 * RequestFactory previously ignored SERVER_PORT while the session cookie and
 * HSTS decisions used it. All three now share this resolver, so a direct TLS
 * listener that reports port 443 without setting HTTPS builds a consistent
 * HTTPS request URL.
 */
final readonly class RequestSchemeResolver
{
    private const array HTTPS_VALUES = ['on', '1', 'true'];

    /**
     * @param array<string, mixed>|null $server Defaults to $_SERVER; tests can
     *                                          pass an explicit server array.
     */
    public function isHttps(?array $server = null): bool
    {
        $server ??= $_SERVER;

        $https = $server['HTTPS'] ?? null;
        if (is_string($https) && in_array(strtolower($https), self::HTTPS_VALUES, true)) {
            return true;
        }

        $forwardedProto = $server['HTTP_X_FORWARDED_PROTO'] ?? null;
        if (is_string($forwardedProto)) {
            $scheme = strtolower(trim(explode(',', $forwardedProto)[0]));
            if ($scheme === 'https') {
                return true;
            }
        }

        $serverPort = $server['SERVER_PORT'] ?? null;
        return $serverPort === '443' || $serverPort === 443;
    }

    /**
     * @param array<string, mixed>|null $server Defaults to $_SERVER.
     */
    public function getScheme(?array $server = null): string
    {
        return $this->isHttps($server) ? 'https' : 'http';
    }
}

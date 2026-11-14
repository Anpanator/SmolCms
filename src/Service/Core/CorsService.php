<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use ValueError;

final readonly class CorsService
{
    private const string ALLOWED_METHODS = 'POST, OPTIONS';
    private const string ALLOWED_HEADERS = 'Authorization, Content-Type';
    private const string MAX_AGE_SECONDS = '86400';
    private const string BEARER_PATTERN = '/^Bearer\s+\S+$/i';

    private HandlerMetadata $handlerMetadata;

    public function __construct(?HandlerMetadata $handlerMetadata = null)
    {
        $this->handlerMetadata = $handlerMetadata ?? new HandlerMetadata();
    }

    public function isCrossOrigin(Request $request): bool
    {
        $fetchSite = self::getHeader($request, HttpHeader::SEC_FETCH_SITE->value);
        if ($fetchSite !== null && strcasecmp(trim($fetchSite), 'same-origin') !== 0) {
            return true;
        }

        $origin = self::getHeader($request, HttpHeader::ORIGIN->value);
        if ($origin !== null) {
            return !$this->matchesRequestOrigin($request, $origin);
        }

        // Sec-Fetch-Site: same-origin is authoritative when no Origin is sent.
        if ($fetchSite !== null) {
            return false;
        }

        // Older browsers and non-browser agents may omit Origin on POST but send
        // a Referer. Fall back to it rather than treating the request as unknown.
        $referer = self::getHeader($request, HttpHeader::REFERER->value);
        if ($referer !== null) {
            return !$this->matchesRequestOrigin($request, $referer);
        }

        return false;
    }

    /**
     * Whether the request carries the browser Origin/Sec-Fetch-Site signals.
     * The CSRF guard uses this to decide when a synchronizer token is required.
     */
    public function hasFetchMetadata(Request $request): bool
    {
        return self::getHeader($request, HttpHeader::ORIGIN->value) !== null
            || self::getHeader($request, HttpHeader::SEC_FETCH_SITE->value) !== null;
    }

    public function isCorsEnabled(object $controller, string $handler): bool
    {
        return $this->handlerMetadata->isCorsEnabled($controller, $handler);
    }

    public function isApiEnabled(object $controller, string $handler): bool
    {
        return $this->handlerMetadata->isApiEnabled($controller, $handler);
    }

    public function isCrossOriginApiKeyRequest(Request $request, object $controller, string $handler): bool
    {
        return $this->isCrossOrigin($request)
            && $this->isCorsEnabled($controller, $handler)
            && $this->isApiEnabled($controller, $handler)
            && $this->hasBearerAuthorization($request)
            && !$this->hasSessionCookie($request);
    }

    public function addResponseHeaders(Request $request, Response $response): void
    {
        if (self::getHeader($request, HttpHeader::ORIGIN->value) === null) {
            return;
        }

        $response->addHeader(HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN->value, '*');
        if ($request->method !== HttpMethod::OPTIONS) {
            return;
        }

        $response->addHeader(HttpHeader::ACCESS_CONTROL_ALLOW_METHODS->value, self::ALLOWED_METHODS);
        $response->addHeader(HttpHeader::ACCESS_CONTROL_ALLOW_HEADERS->value, self::ALLOWED_HEADERS);
        $response->addHeader(HttpHeader::ACCESS_CONTROL_MAX_AGE->value, self::MAX_AGE_SECONDS);
    }

    public function hasBearerAuthorization(Request $request): bool
    {
        $authorization = self::getHeader($request, HttpHeader::AUTHORIZATION->value);
        return $authorization !== null
            && preg_match(self::BEARER_PATTERN, trim($authorization)) === 1;
    }

    public function hasSessionCookie(Request $request): bool
    {
        $cookieHeader = self::getHeader($request, HttpHeader::COOKIE->value);
        if ($cookieHeader !== null) {
            foreach (explode(';', $cookieHeader) as $cookie) {
                $name = trim(explode('=', $cookie, 2)[0]);
                if ($name === SessionService::SESSION_NAME) {
                    return true;
                }
            }
        }

        return isset($_COOKIE[SessionService::SESSION_NAME]);
    }

    public static function getHeader(Request $request, string $headerName): ?string
    {
        foreach ($request->headers as $name => $value) {
            if (is_string($name) && strcasecmp($name, $headerName) === 0) {
                return is_string($value) ? $value : '';
            }
        }
        return null;
    }

    /**
     * Compares scheme, host, and port rather than the host alone. SameSite
     * cookies ignore scheme and port, so both must be part of the origin check.
     */
    private function matchesRequestOrigin(Request $request, string $origin): bool
    {
        $origin = trim($origin);
        if ($origin === '') {
            return false;
        }

        try {
            $originParts = parse_url($origin);
        } catch (ValueError) {
            return false;
        }
        if ($originParts === false
            || !isset($originParts['scheme'], $originParts['host'])
            || isset($originParts['user'])
            || isset($originParts['pass'])) {
            return false;
        }

        $originScheme = strtolower($originParts['scheme']);
        $requestScheme = strtolower($request->url->protocol);
        if ($originScheme !== $requestScheme
            || strcasecmp($originParts['host'], $request->url->host) !== 0) {
            return false;
        }

        return $this->normalizePort($originParts['port'] ?? null, $originScheme)
            === $this->normalizePort($request->url->port, $requestScheme);
    }

    private function normalizePort(?int $port, string $scheme): ?int
    {
        if ($port !== null) {
            return $port;
        }

        return match ($scheme) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }
}

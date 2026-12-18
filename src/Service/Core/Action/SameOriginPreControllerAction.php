<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Action;

use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\RouteEnum;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\Session\SessionService;

final readonly class SameOriginPreControllerAction implements PreControllerAction
{
    private const array UNSAFE_METHODS = [
        HttpMethod::POST,
        HttpMethod::PUT,
        HttpMethod::PATCH,
        HttpMethod::DELETE,
    ];

    public function __construct(
        private CorsService    $corsService,
        private SessionService $sessionService,
    )
    {
    }

    public function appliesTo(Request $request, object $controller, string $handler): bool
    {
        return in_array($request->method, [HttpMethod::POST, HttpMethod::PUT, HttpMethod::PATCH, HttpMethod::DELETE], true);
    }

    public function process(Request $request, object $controller, string $handler, array &$handlerArguments): ?Response
    {
        if (!$this->appliesTo($request, $controller, $handler)) {
            return null;
        }

        $presentedToken = $request->getHeader(HttpHeader::X_CSRF_TOKEN->value);
        $hasValidToken = $presentedToken !== null
            && $this->sessionService->validateCsrfToken($presentedToken);
        $originUnverified = $this->corsService->isOriginUnverified($request);

        // Fetch Metadata and configured origins remain the first line of
        // defence. Missing metadata is unverified rather than same-origin; a
        // valid synchronizer token is the explicit alternative for clients
        // that cannot supply browser metadata. Known cross-origin requests
        // remain rejected even when they carry a token.
        if ($this->corsService->isCrossOrigin($request)) {
            // A deliberate non-browser Bearer client has no Fetch Metadata or
            // Origin/Referer. Preserve that API-key-only path even when the
            // handler is not CORS-enabled; a known cross-origin browser request
            // still has to use the explicit CORS path below.
            if ($originUnverified && $this->isApiKeyRequest($request, $controller, $handler)) {
                return null;
            }
            // The upload endpoint accepts known cross-origin Bearer-authenticated
            // requests only when the handler opted into CORS/API auth and the
            // request carries no ambient session cookie.
            if ($this->corsService->isCrossOriginApiKeyRequest($request, $controller, $handler)) {
                return null;
            }
            if ($originUnverified && $hasValidToken) {
                return null;
            }
            return new Response(HttpStatus::FORBIDDEN);
        }

        // A same-origin Bearer token is not ambient authority either, so
        // API-key requests do not need a CSRF token. A session cookie takes
        // precedence during authentication and therefore keeps the session
        // CSRF requirements.
        if ($this->isApiKeyRequest($request, $controller, $handler)) {
            return null;
        }

        $sessionUser = $this->sessionService->getUserData();
        if ($sessionUser === null) {
            // Anonymous login and registration can use either positive
            // same-origin proof or the pre-session synchronizer token issued
            // by GET /api/session. Other anonymous unsafe requests receive the
            // same fail-closed treatment rather than an implicit exemption.
            if ($hasValidToken || $this->corsService->isTrustedSameOrigin($request)) {
                return null;
            }
            return new Response(HttpStatus::FORBIDDEN);
        }

        if ($presentedToken !== null) {
            $sessionToken = $this->sessionService->getCsrfToken();
            if ($sessionToken === null || !hash_equals($sessionToken, $presentedToken)) {
                // A browser page can outlive its session (expiry, a login in
                // another tab, or a server-side logout). Blocking login/logout
                // on the stale token would leave the UI stuck with no way to
                // recover. Cross-origin requests were already rejected above,
                // and same-origin fetch metadata or a configured trusted
                // origin is authoritative here, so the session lifecycle
                // endpoints may proceed without a token match.
                if ($this->allowsStaleToken($request)) {
                    return null;
                }
                return new Response(HttpStatus::FORBIDDEN);
            }
            return null;
        }

        // Browsers send Origin or Sec-Fetch-Site on unsafe requests. Clients
        // without trusted same-origin metadata must present the synchronizer
        // token instead of being silently exempted.
        if ($this->corsService->isTrustedSameOrigin($request)) {
            return null;
        }

        return new Response(HttpStatus::FORBIDDEN);
    }

    /**
     * Login and logout are the recovery paths for a stale client session.
     * Accepting their outdated token is safe once browser metadata or a
     * configured trusted origin proves the request is same-origin; no other
     * unsafe handler gets this exemption.
     */
    private function allowsStaleToken(Request $request): bool
    {
        if (!$this->corsService->isTrustedSameOrigin($request)) {
            return false;
        }

        return in_array(
            $request->url->path,
            [RouteEnum::LOGIN->path(), RouteEnum::LOGOUT->path()],
            true,
        );
    }

    private function isApiKeyRequest(Request $request, object $controller, string $handler): bool
    {
        return $this->corsService->isApiEnabled($controller, $handler)
            && $this->corsService->hasBearerAuthorization($request)
            && !$this->corsService->hasSessionCookie($request);
    }
}

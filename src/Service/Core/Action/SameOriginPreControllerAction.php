<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Action;

use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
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

    private SessionService $sessionService;

    public function __construct(
        private CorsService    $corsService,
        ?SessionService        $sessionService = null,
    )
    {
        $this->sessionService = $sessionService ?? new SessionService();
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

        // Origin/Sec-Fetch-Site/Referer remain the first line of defence.
        if ($this->corsService->isCrossOrigin($request)) {
            // The upload endpoint accepts cross-origin Bearer-authenticated
            // requests, but only when the handler opted into CORS/API auth and
            // the request carries no ambient session cookie.
            if ($this->corsService->isCrossOriginApiKeyRequest($request, $controller, $handler)) {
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
            return null;
        }

        $presentedToken = CorsService::getHeader($request, HttpHeader::X_CSRF_TOKEN->value);
        if ($presentedToken !== null) {
            $sessionToken = $this->sessionService->getCsrfToken();
            if ($sessionToken === null || !hash_equals($sessionToken, $presentedToken)) {
                return new Response(HttpStatus::FORBIDDEN);
            }
            return null;
        }

        // Browsers send Origin or Sec-Fetch-Site on unsafe requests. Clients that
        // send neither must present the synchronizer token instead of being
        // silently exempted.
        if ($this->corsService->hasFetchMetadata($request)) {
            return null;
        }

        return new Response(HttpStatus::FORBIDDEN);
    }

    private function isApiKeyRequest(Request $request, object $controller, string $handler): bool
    {
        return $this->corsService->isApiEnabled($controller, $handler)
            && $this->corsService->hasBearerAuthorization($request)
            && !$this->corsService->hasSessionCookie($request);
    }
}

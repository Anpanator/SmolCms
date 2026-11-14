<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Action;

use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;

/**
 * API routes only understand JSON request bodies. Multipart uploads and empty
 * bodies remain valid on their own routes.
 */
final readonly class ContentTypePreControllerAction implements PreControllerAction
{
    private const string API_PATH_PREFIX = '/api/';

    public function appliesTo(Request $request, object $controller, string $handler): bool
    {
        return $request->bodyPresent && $this->isJsonRoute($request->url->path);
    }

    public function process(Request $request, object $controller, string $handler, array &$handlerArguments): ?Response
    {
        if (!$this->appliesTo($request, $controller, $handler)) {
            return null;
        }

        if ($request->isJsonContentType()) {
            return null;
        }

        return new Response(HttpStatus::UNSUPPORTED_MEDIA_TYPE);
    }

    private function isJsonRoute(string $path): bool
    {
        return $path === '/api' || str_starts_with($path, self::API_PATH_PREFIX);
    }
}

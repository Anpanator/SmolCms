<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;

/**
 * The response shared by id-based controller actions that report whether the
 * requested object existed: 204 when the action changed something, 404 when it
 * did not.
 */
final class ActionResultResponse
{
    private function __construct()
    {
    }

    public static function fromResult(bool $changed): Response
    {
        return $changed
            ? new JsonResponse(status: HttpStatus::NO_CONTENT)
            : new Response(HttpStatus::NOT_FOUND);
    }
}

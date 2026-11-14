<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\HealthService;

readonly class HealthController
{
    public function __construct(private HealthService $healthService)
    {
    }

    public function getAction(EmptyRequest $request): Response
    {
        return new Response(
            $this->healthService->isDatabaseReachable()
                ? HttpStatus::OK
                : HttpStatus::SERVICE_UNAVAILABLE,
        );
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Controller\Project;

use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Response\Response;
use SmolCms\Test\Service\OpenApi\Fixture\Conflict\OpenApiFixtureRequest as ConflictingOpenApiFixtureRequest;
use SmolCms\Test\Service\OpenApi\Fixture\OpenApiFixtureRequest;

/**
 * Routing fixture for the OpenAPI generator test. It deliberately lives in the
 * project controller namespace so the generator treats it exactly like a real
 * project controller, without touching the production route table.
 */
final readonly class OpenApiFixtureController
{
    public function createAction(OpenApiFixtureRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function createConflictingAction(ConflictingOpenApiFixtureRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }
}

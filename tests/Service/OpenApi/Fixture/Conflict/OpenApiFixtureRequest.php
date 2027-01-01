<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\OpenApi\Fixture\Conflict;

use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;

readonly class OpenApiFixtureRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        public string $conflicting,
    ) {
        parent::__construct($rawRequest);
    }
}

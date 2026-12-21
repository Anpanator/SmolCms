<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Project\Attribute\ValidateTaskIdentifier;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;

readonly class TaskDependencyRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateTaskIdentifier]
        #[OpenApiProperty(
            description: 'Positive numeric task ID or canonical globally unique Project ID.',
            schema: [
                'oneOf' => [
                    ['type' => 'integer', 'minimum' => 1],
                    ['type' => 'string'],
                ],
                'nullable' => true,
            ],
        )]
        public int|string|null $dependsOnTaskId,
    )
    {
        parent::__construct($rawRequest);
    }
}

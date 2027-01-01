<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Project\Attribute\ValidateFieldValueMap;
use SmolCms\Data\Request\Project\Attribute\ValidateInitialStates;
use SmolCms\Data\Request\Project\Attribute\ValidatePositiveIdList;
use SmolCms\Data\Request\Project\Attribute\ValidateTaskIdentifierList;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateRange;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;


readonly class TaskCreateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateStringSize(maxLength: 255, trim: true)]
        public ?string $title,
        #[ValidateNotNull]
        #[ValidateRange(min: 1, max: 10)]
        #[OpenApiProperty(description: 'Priority from 1 (highest, most important) to 10 (lowest).')]
        public ?int $priority,
        #[ValidateNotNull]
        #[ValidatePositiveIdList(allowEmpty: false)]
        public ?array $projectIds,
        #[OpenApiProperty(description: 'Task description. Supports Discord-style Markdown.')]
        #[ValidateStringSize(maxLength: 10000)]
        public ?string $description = null,
        #[OpenApiProperty(
            description: 'Optional task IDs; each may be a positive numeric task ID or canonical globally unique Project ID.',
            schema: [
                'type' => 'array',
                'nullable' => true,
                'items' => [
                    'oneOf' => [
                        ['type' => 'integer', 'minimum' => 1],
                        ['type' => 'string'],
                    ],
                ],
            ],
        )]
        #[ValidateTaskIdentifierList]
        public ?array $dependencyIds = null,
        #[ValidateFieldValueMap]
        public ?array $fieldValues = null,
        #[ValidateInitialStates]
        public ?array $initialStates = null,
    )
    {
        parent::__construct($rawRequest);
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Project\Attribute\ValidateFieldValueMap;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateRange;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class TaskUpdateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateRange(min: 1, max: PHP_INT_MAX)]
        #[OpenApiProperty(description: 'Task revision from detail/search; a stale revision is rejected with 409.')]
        public ?int $revision,
        #[ValidateStringSize(maxLength: 255, trim: true)]
        public ?string $title = null,
        #[OpenApiProperty(description: 'Task description. Supports Discord-style Markdown.')]
        #[ValidateStringSize(maxLength: 10000)]
        public ?string $description = null,
        #[ValidateRange(min: 1, max: 10)]
        #[OpenApiProperty(description: 'Priority from 1 (highest, most important) to 10 (lowest).')]
        public ?int $priority = null,
        #[ValidateFieldValueMap]
        public ?array $fieldValues = null,
    )
    {
        parent::__construct($rawRequest);
    }
}

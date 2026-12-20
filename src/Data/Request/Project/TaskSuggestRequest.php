<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Project\TaskService;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class TaskSuggestRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidateNotNull]
        #[ValidateStringSize(
            minLength: TaskService::SUGGEST_QUERY_MIN_LENGTH,
            maxLength: TaskService::SUGGEST_QUERY_MAX_LENGTH,
            trim: true,
        )]
        #[OpenApiProperty(description: 'Partial, Unicode case-folded task title or visible Project ID search (maximum five tasks).')]
        public ?string $q = null,
    ) {
        parent::__construct($rawRequest);
    }
}

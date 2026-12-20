<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class ProjectListRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidateStringSize(
            minLength: ProjectService::LIST_QUERY_MIN_LENGTH,
            maxLength: ProjectService::LIST_QUERY_MAX_LENGTH,
            trim: true,
        )]
        #[OpenApiProperty(description: 'Optional partial, Unicode case-folded project-name search (maximum five results).')]
        public ?string $q = null,
    ) {
        parent::__construct($rawRequest);
    }
}

<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Validation\Attribute\ValidateIntegerString;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class ProjectBoardRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidateIntegerString(min: 1, max: ProjectService::MAX_DONE_LIMIT)]
        #[OpenApiProperty(description: 'Number of Done and Rejected tasks to return (default 10, maximum 50).')]
        public ?string $doneLimit,
        #[FromQuery]
        #[ValidateIntegerString(min: 0, max: PHP_INT_MAX)]
        #[OpenApiProperty(description: 'Number of Done and Rejected tasks to skip.')]
        public ?string $doneOffset,
        #[FromQuery]
        #[ValidateStringSize(maxLength: ProjectService::BOARD_QUERY_MAX_LENGTH, trim: true)]
        #[OpenApiProperty(description: 'Partial, case-insensitive task title or Project ID search.')]
        public ?string $q = null,
        #[FromQuery]
        #[OpenApiProperty(
            description: 'Map of custom field ID to filter value.',
            style: 'deepObject',
            additionalPropertiesType: 'string',
        )]
        public ?array $fieldValues = null,
    )
    {
        parent::__construct($rawRequest);
    }
}

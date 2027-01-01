<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\Project\Attribute\ValidateSearchFieldFilters;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Validation\Attribute\ValidateCalendarDate;
use SmolCms\Service\Validation\Attribute\ValidateIntegerString;
use SmolCms\Service\Validation\Attribute\ValidateNotGreaterThan;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class TaskSearchRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidateStringSize(maxLength: 255, trim: true)]
        public ?string $q = null,
        #[FromQuery]
        #[ValidateIntegerString(min: 1, max: PHP_INT_MAX)]
        public ?string $projectId = null,
        #[FromQuery]
        #[ValidateSearchFieldFilters]
        #[OpenApiProperty(
            description: 'Map of custom field ID to filter value. Requires projectId.',
            style: 'deepObject',
            additionalPropertiesType: 'string',
        )]
        public ?array $fieldValues = null,
        #[FromQuery]
        #[ValidateStringSize(maxLength: 255, trim: true)]
        public ?string $projectIdValue = null,
        #[FromQuery]
        #[ValidateIntegerString(min: 1, max: PHP_INT_MAX)]
        public ?string $stateId = null,
        #[FromQuery]
        #[ValidateStringSize(maxLength: 100, trim: true)]
        public ?string $state = null,
        #[FromQuery]
        #[ValidateIntegerString(min: 1, max: 10)]
        #[ValidateNotGreaterThan(property: 'priorityMax')]
        #[OpenApiProperty(description: 'Minimum priority filter (1 is highest, 10 is lowest).')]
        public ?string $priorityMin = null,
        #[FromQuery]
        #[ValidateIntegerString(min: 1, max: 10)]
        #[OpenApiProperty(description: 'Maximum priority filter (1 is highest, 10 is lowest).')]
        public ?string $priorityMax = null,
        #[FromQuery]
        #[ValidateCalendarDate]
        public ?string $createdFrom = null,
        #[FromQuery]
        #[ValidateCalendarDate]
        public ?string $createdTo = null,
        #[FromQuery]
        #[ValidateIntegerString(min: 1, max: 1_000_000_000)]
        public ?string $page = null,
        #[FromQuery]
        #[ValidateIntegerString(min: 1, max: 100)]
        public ?string $perPage = null,
    )
    {
        parent::__construct($rawRequest);
    }
}

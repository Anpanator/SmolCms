<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateRange;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class TaskCreateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateStringSize(minLength: 1, maxLength: 255, trim: true)]
        public ?string $title,
        #[ValidateNotNull]
        #[ValidateRange(min: 1, max: 10)]
        public ?int $priority,
        #[ValidateNotNull]
        public ?array $projectIds,
        #[ValidateStringSize(maxLength: 10000)]
        public ?string $description = null,
        public ?array $dependencyIds = null,
        public ?array $fieldValues = null,
        public ?array $initialStates = null,
    )
    {
        parent::__construct($rawRequest);
    }
}

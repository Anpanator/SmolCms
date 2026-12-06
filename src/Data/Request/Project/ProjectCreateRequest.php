<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateRegex;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class ProjectCreateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateStringSize(minLength: 1, maxLength: ProjectService::NAME_MAX_LENGTH, trim: true)]
        public ?string $name,
        #[ValidateNotNull]
        #[ValidateStringSize(minLength: 1, maxLength: ProjectService::SLUG_MAX_LENGTH, trim: true)]
        #[ValidateRegex(ProjectService::SLUG_PATTERN)]
        public ?string $slug,
        #[ValidateNotNull]
        #[ValidateStringSize(minLength: 1, maxLength: ProjectService::TASK_SHORT_MAX_LENGTH, trim: true)]
        #[ValidateRegex(ProjectService::TASK_SHORT_PATTERN)]
        public ?string $taskShort,
    )
    {
        parent::__construct($rawRequest);
    }
}

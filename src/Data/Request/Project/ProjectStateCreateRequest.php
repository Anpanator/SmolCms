<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class ProjectStateCreateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateStringSize(minLength: 1, maxLength: ProjectService::STATE_NAME_MAX_LENGTH, trim: true)]
        public ?string $name,
        #[ValidateEnumValue(ProjectStateKind::class)]
        public ?string $kind,
    )
    {
        parent::__construct($rawRequest);
    }
}

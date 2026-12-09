<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Constant\TaskCommentDecisionLimits;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Validation\Attribute\ValidateDecisionResolution;
use SmolCms\Service\Validation\Attribute\ValidateRange;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class TaskCommentDecisionResolveRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[OpenApiProperty(description: 'ID of one option belonging to this decision.')]
        #[ValidateRange(min: 1, max: PHP_INT_MAX)]
        #[ValidateDecisionResolution]
        public ?int $optionId = null,
        #[OpenApiProperty(
            description: 'Custom explanation; a new option labelled "Custom decision" is appended and chosen.'
        )]
        #[ValidateStringSize(
            minLength: 1,
            maxLength: TaskCommentDecisionLimits::MAX_CUSTOM_TEXT_LENGTH,
            trim: true,
        )]
        public ?string $customText = null,
    )
    {
        parent::__construct($rawRequest);
    }
}

<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class TaskCommentRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[OpenApiProperty(description: 'Comment text.')]
        #[ValidateNotNull]
        #[ValidateStringSize(minLength: 1, maxLength: TaskCommentService::MAX_BODY_LENGTH, trim: true)]
        public ?string $body,
    )
    {
        parent::__construct($rawRequest);
    }
}

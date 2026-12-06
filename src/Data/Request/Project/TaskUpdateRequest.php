<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Validation\Attribute\ValidateRange;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class TaskUpdateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateStringSize(minLength: 1, maxLength: 255, trim: true)]
        public ?string $title = null,
        #[ValidateStringSize(maxLength: 10000)]
        public ?string $description = null,
        #[ValidateRange(min: 1, max: 10)]
        public ?int $priority = null,
        public ?array $fieldValues = null,
    )
    {
        parent::__construct($rawRequest);
    }
}

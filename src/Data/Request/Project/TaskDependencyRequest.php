<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateRange;

readonly class TaskDependencyRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateRange(min: 1, max: PHP_INT_MAX)]
        public ?int $dependsOnTaskId,
    )
    {
        parent::__construct($rawRequest);
    }
}

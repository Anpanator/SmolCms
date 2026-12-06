<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Validation\Attribute\ValidateIntegerString;

readonly class ProjectBoardRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidateIntegerString(min: 1, max: ProjectService::MAX_DONE_LIMIT)]
        public ?string $doneLimit,
        #[FromQuery]
        #[ValidateIntegerString(min: 0, max: PHP_INT_MAX)]
        public ?string $doneOffset,
    )
    {
        parent::__construct($rawRequest);
    }
}

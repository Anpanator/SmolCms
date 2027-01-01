<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Request\Project\Attribute\ValidatePositiveId;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Validation\Attribute\ValidateDifferentFrom;

readonly class ProjectStateRemoveRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidatePositiveId]
        public int|string|null $stateId,
        #[ValidatePositiveId]
        #[ValidateDifferentFrom(property: 'stateId')]
        public int|string|null $replacementStateId,
    )
    {
        parent::__construct($rawRequest);
    }
}

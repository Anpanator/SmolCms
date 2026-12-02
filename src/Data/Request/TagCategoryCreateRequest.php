<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Service\Validation\Attribute\ValidateCategoryName;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;

readonly class TagCategoryCreateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateCategoryName]
        public ?string $name,
    )
    {
        parent::__construct($rawRequest);
    }
}

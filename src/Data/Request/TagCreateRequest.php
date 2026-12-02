<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Service\Validation\Attribute\ValidateTagCategoryExists;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateTagName;

readonly class TagCreateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateTagName]
        public ?string $name,
        #[ValidateTagCategoryExists]
        public ?string $category,
    )
    {
        parent::__construct($rawRequest);
    }
}

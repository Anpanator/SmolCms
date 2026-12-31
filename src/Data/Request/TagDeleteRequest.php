<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateTagName;

readonly class TagDeleteRequest extends ValidatedRequest
{
    public function __construct(
        Request        $rawRequest,
        #[ValidateNotNull]
        #[ValidateTagName(allowReserved: true)]
        public ?string $name,
    )
    {
        parent::__construct($rawRequest);
    }
}

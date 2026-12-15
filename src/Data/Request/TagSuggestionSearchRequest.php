<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class TagSuggestionSearchRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidateStringSize(maxLength: TagInputLimits::MAX_TAG_LENGTH, trim: true)]
        public ?string $q,
    ) {
        parent::__construct($rawRequest);
    }
}

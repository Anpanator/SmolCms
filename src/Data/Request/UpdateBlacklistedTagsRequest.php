<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Data\Constant\BlacklistedTagLimits;
use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Service\Validation\Attribute\ValidateBlacklistedTags;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class UpdateBlacklistedTagsRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateStringSize(maxLength: TagInputLimits::MAX_TAG_LIST_LENGTH)]
        #[ValidateBlacklistedTags(maxCount: BlacklistedTagLimits::MAX_COUNT)]
        public ?string $blacklistedTags,
    )
    {
        parent::__construct($rawRequest);
    }
}

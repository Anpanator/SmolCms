<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Service\Tag\TagQueryService;
use SmolCms\Service\Validation\Attribute\ValidatePage;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class TagListRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidatePage(itemsPerPage: TagQueryService::BROWSE_PER_PAGE)]
        public ?string $page,
        #[FromQuery]
        #[ValidateStringSize(maxLength: TagInputLimits::MAX_TAG_LENGTH, trim: true)]
        public ?string $q,
    ) {
        parent::__construct($rawRequest);
    }
}

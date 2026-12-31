<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\Service\Validation\Attribute\ValidateMaxTagCount;
use SmolCms\Service\Validation\Attribute\ValidatePage;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;
use SmolCms\Service\Validation\Attribute\ValidateTagList;

readonly class ImageListRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidatePage(itemsPerPage: ImageQueryService::IMAGES_PER_PAGE)]
        public ?string $page,
        #[FromQuery]
        #[ValidateStringSize(minLength: 1, maxLength: TagInputLimits::MAX_TAG_LIST_LENGTH)]
        #[ValidateMaxTagCount(maxCount: TagInputLimits::MAX_TAG_COUNT)]
        #[ValidateTagList(allowReserved: true)]
        public ?string $tags,
    ) {
        parent::__construct($rawRequest);
    }
}

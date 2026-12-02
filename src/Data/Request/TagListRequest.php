<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Validation\Attribute\ValidatePage;

readonly class TagListRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidatePage(itemsPerPage: TagService::BROWSE_PER_PAGE)]
        public ?string $page,
        #[FromQuery]
        public ?string $q,
    ) {
        parent::__construct($rawRequest);
    }
}

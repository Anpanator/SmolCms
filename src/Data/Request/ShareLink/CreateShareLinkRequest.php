<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\ShareLink;

use SmolCms\Data\Constant\ShareLinkLimits;
use SmolCms\Data\Constant\ShareLinkPage;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateShareLinkParameters;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class CreateShareLinkRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateEnumValue(ShareLinkPage::class)]
        public ?string $page = null,
        #[ValidateNotNull]
        #[ValidateShareLinkParameters]
        public ?array $parameters = null,
        #[ValidateStringSize(
            maxLength: ShareLinkLimits::MAX_NAME_LENGTH,
            trim: true,
        )]
        public ?string $name = null,
        public ?bool $permanent = false,
    ) {
        parent::__construct($rawRequest);
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Data\Constant\ImageRating;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateRange;

readonly class ImageRatingRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateRange(min: 1, max: PHP_INT_MAX)]
        public ?int $imageId,
        #[ValidateNotNull]
        #[ValidateEnumValue(ImageRating::class)]
        public ?string $rating,
    ) {
        parent::__construct($rawRequest);
    }
}

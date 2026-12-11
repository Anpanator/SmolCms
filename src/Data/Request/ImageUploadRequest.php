<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Data\Request\Attribute\FromFiles;

readonly class ImageUploadRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromFiles]
        public ?array $files = null,
    ) {
        parent::__construct($rawRequest);
    }
}

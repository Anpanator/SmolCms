<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Service\Validation\ImageUploadValidator;

/**
 * Upload validator stub for functional upload tests. getStatusForFiles() runs
 * at the upload service boundary; outside a real SAPI upload the production
 * is_uploaded_file() check would reject every fixture path.
 */
readonly class UploadAllowingImageUploadValidator extends ImageUploadValidator
{
    public function __construct(private int $maxTotalBytes = PHP_INT_MAX)
    {
    }

    public function getStatusForFiles(array $files): HttpStatus
    {
        return HttpStatus::OK;
    }

    public function getMaxTotalBytes(): int
    {
        return $this->maxTotalBytes;
    }
}

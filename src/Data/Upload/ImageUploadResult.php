<?php
declare(strict_types=1);

namespace SmolCms\Data\Upload;

use SmolCms\Data\Persistence\ImageEntity;

/**
 * Outcome of one upload batch. A failed batch has no images: every file is
 * validated before the first image is stored, so a rejection leaves no rows,
 * files, or audit entries behind.
 */
readonly class ImageUploadResult
{
    /**
     * @param list<ImageEntity> $images
     */
    private function __construct(
        public array               $images,
        public ?ImageUploadFailure $failure,
    ) {
    }

    /**
     * @param list<ImageEntity> $images
     */
    public static function uploaded(array $images): self
    {
        return new self($images, null);
    }

    public static function failed(ImageUploadFailure $failure): self
    {
        return new self([], $failure);
    }

    public function isSuccess(): bool
    {
        return $this->failure === null;
    }
}

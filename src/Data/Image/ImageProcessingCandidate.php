<?php

declare(strict_types=1);

namespace SmolCms\Data\Image;

use DateTime;
use SmolCms\Data\Persistence\ImageEntity;

/**
 * One original selected for processing: its checksum-derived file name plus every
 * database row that references the same original, sorted oldest first.
 */
final readonly class ImageProcessingCandidate
{
    /** @param list<ImageEntity> $entities */
    public function __construct(
        public string $fileName,
        public string $checksum,
        public string $extension,
        public array $entities,
        public DateTime $uploadDate,
    ) {
    }
}

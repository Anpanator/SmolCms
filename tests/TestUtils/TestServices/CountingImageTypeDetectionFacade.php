<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Image\ImageTypeDetector;
use SmolCms\Service\Image\ImageTypeDetectionFacade;

/**
 * Detection facade that counts how often upload content is type-detected.
 */
readonly class CountingImageTypeDetectionFacade extends ImageTypeDetectionFacade
{
    public function __construct(
        private ImagePipelineCallCounter $counter,
        ImageTypeDetector ...$detectors,
    )
    {
        parent::__construct(...$detectors);
    }

    public function getImageType(string $fileContent): ?ImageType
    {
        $this->counter->typeDetections++;
        return parent::getImageType($fileContent);
    }
}

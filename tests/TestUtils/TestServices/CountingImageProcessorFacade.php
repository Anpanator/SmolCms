<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use GdImage;
use SmolCms\Data\Image\ImageType;
use SmolCms\Service\Image\ImageProcessorFacade;
use SmolCms\Service\Image\ImageProcessorInterface;

/**
 * Processor facade that counts how often upload content is decoded.
 */
readonly class CountingImageProcessorFacade extends ImageProcessorFacade
{
    public function __construct(
        private ImagePipelineCallCounter $counter,
        ImageProcessorInterface ...$processors,
    )
    {
        parent::__construct(...$processors);
    }

    public function sanitizeImage(string $imageData, ImageType $type): GdImage
    {
        $this->counter->decodes++;
        return parent::sanitizeImage($imageData, $type);
    }
}

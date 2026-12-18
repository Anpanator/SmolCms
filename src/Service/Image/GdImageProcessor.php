<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use GdImage;
use InvalidArgumentException;
use SmolCms\Data\Image\ImageType;

/**
 * Decodes image data through GD for one detected image type. GD uses the same
 * decoder for every supported format, so the type only selects the error
 * message and identifies which facade slot this instance fills.
 */
readonly class GdImageProcessor implements ImageProcessorInterface
{
    private ImageType $imageType;

    /**
     * The union keeps string literals usable from service configuration while
     * production code passes the enum directly.
     */
    public function __construct(ImageType|string $imageType)
    {
        $this->imageType = $imageType instanceof ImageType ? $imageType : ImageType::from($imageType);
    }

    public function getType(): ImageType
    {
        return $this->imageType;
    }

    public function sanitize(string $imageData): GdImage
    {
        $image = imagecreatefromstring($imageData);
        if ($image === false) {
            throw new InvalidArgumentException(
                'Invalid ' . strtoupper($this->imageType->value) . ' image data'
            );
        }

        return GdImageNormalizer::toTruecolor($image);
    }
}

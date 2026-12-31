<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

/** Orientation values accepted by the `orientation` image search meta tag. */
enum ImageOrientation: string
{
    case LANDSCAPE = 'landscape';
    case PORTRAIT = 'portrait';
}

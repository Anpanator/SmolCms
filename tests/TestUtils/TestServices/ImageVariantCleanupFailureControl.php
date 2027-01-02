<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

/** Mutable failure toggle shared with FailableImageVariantCleanupService. */
final class ImageVariantCleanupFailureControl
{
    public bool $shouldFail = false;
}

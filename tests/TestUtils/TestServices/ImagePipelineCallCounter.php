<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

/**
 * Counts the image upload pipeline stages that must run at most once per file.
 */
final class ImagePipelineCallCounter
{
    public int $typeDetections = 0;
    public int $decodes = 0;

    public function reset(): void
    {
        $this->typeDetections = 0;
        $this->decodes = 0;
    }
}

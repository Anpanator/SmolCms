<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use DateTime;

/**
 * System-time source for services whose timestamps need a deterministic test seam.
 * Non-final so tests can substitute a controllable clock through the container.
 */
class Clock
{
    public function now(): DateTime
    {
        return new DateTime();
    }
}

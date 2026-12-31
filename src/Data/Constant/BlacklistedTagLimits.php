<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

final class BlacklistedTagLimits
{
    public const int MAX_COUNT = 6;

    /** @var list<string> */
    public const array DEFAULTS = ['rating: hardcore', 'ai generated'];

    private function __construct()
    {
    }
}

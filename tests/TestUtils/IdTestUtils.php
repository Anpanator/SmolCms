<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use LogicException;

/** Shared assertion helper for fixture entities that must have been persisted. */
final class IdTestUtils
{
    private function __construct()
    {
    }

    public static function requireId(?int $id): int
    {
        return $id ?? throw new LogicException('Expected a persisted entity ID.');
    }
}

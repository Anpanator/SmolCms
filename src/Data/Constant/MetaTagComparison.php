<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

/** Comparison operators accepted by image search meta tags. */
enum MetaTagComparison
{
    case EQUALS;
    case LESS_THAN;
    case GREATER_THAN;

    public static function fromModifier(string $modifier): ?self
    {
        return match ($modifier) {
            '<' => self::LESS_THAN,
            '>' => self::GREATER_THAN,
            default => null,
        };
    }
}

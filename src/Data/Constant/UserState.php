<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

/** Account states stored in `user.state`; the schema's CHECK constraint lists the same values. */
enum UserState: string
{
    case ACTIVE = 'active';
    case DISABLED = 'disabled';
    case BANNED = 'banned';

    public static function isActive(string $state): bool
    {
        return $state === self::ACTIVE->value;
    }
}

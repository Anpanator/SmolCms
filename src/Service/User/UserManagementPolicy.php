<?php

declare(strict_types=1);

namespace SmolCms\Service\User;

use SmolCms\Data\Constant\AccessLevel;

/**
 * Single source of truth for user-management authorization rules.
 *
 * A moderator may change neither their own account nor a user at or above their
 * own access level, and may not grant a level at or above their own. The
 * controller loads the target, calls this as a fast-fail before related
 * lookups, and UserService repeats the check inside its transaction so a direct
 * service call cannot bypass it.
 */
final readonly class UserManagementPolicy
{
    public function canUpdate(
        int         $actorId,
        AccessLevel $actorLevel,
        int         $targetId,
        AccessLevel $targetLevel,
        AccessLevel $requestedLevel,
    ): bool
    {
        return $this->canManageTarget($actorId, $actorLevel, $targetId, $targetLevel)
            && $requestedLevel->value < $actorLevel->value;
    }

    public function canReset(
        int         $actorId,
        AccessLevel $actorLevel,
        int         $targetId,
        AccessLevel $targetLevel,
    ): bool
    {
        return $this->canManageTarget($actorId, $actorLevel, $targetId, $targetLevel);
    }

    private function canManageTarget(
        int         $actorId,
        AccessLevel $actorLevel,
        int         $targetId,
        AccessLevel $targetLevel,
    ): bool
    {
        return $actorId !== $targetId
            && $targetLevel->value < $actorLevel->value;
    }
}

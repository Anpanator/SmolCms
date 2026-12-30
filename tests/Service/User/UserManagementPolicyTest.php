<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\User;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Service\User\UserManagementPolicy;
use SmolCms\TestUtils\SimpleTestCase;

class UserManagementPolicyTest extends SimpleTestCase
{
    /** @return array<string, array{int, AccessLevel, int, AccessLevel, AccessLevel, bool}> */
    public static function updateCases(): array
    {
        return [
            'moderator updates a novice and keeps them below the actor' => [
                10,
                AccessLevel::MOD,
                20,
                AccessLevel::NOVICE,
                AccessLevel::NOVICE,
                true,
            ],
            'admin promotes a moderator below the actor' => [
                10,
                AccessLevel::ADMIN,
                20,
                AccessLevel::MOD,
                AccessLevel::WIZARD,
                true,
            ],
            'actor cannot update themself' => [
                10,
                AccessLevel::MOD,
                10,
                AccessLevel::NOVICE,
                AccessLevel::NOVICE,
                false,
            ],
            'actor cannot update a same-level target' => [
                10,
                AccessLevel::MOD,
                20,
                AccessLevel::MOD,
                AccessLevel::NOVICE,
                false,
            ],
            'actor cannot update a higher-level target' => [
                10,
                AccessLevel::MOD,
                20,
                AccessLevel::ADMIN,
                AccessLevel::NOVICE,
                false,
            ],
            'actor cannot grant their own level' => [
                10,
                AccessLevel::MOD,
                20,
                AccessLevel::NOVICE,
                AccessLevel::MOD,
                false,
            ],
            'actor cannot grant a level above their own' => [
                10,
                AccessLevel::MOD,
                20,
                AccessLevel::NOVICE,
                AccessLevel::ADMIN,
                false,
            ],
            'novice cannot update another novice' => [
                10,
                AccessLevel::NOVICE,
                20,
                AccessLevel::NOVICE,
                AccessLevel::NOVICE,
                false,
            ],
        ];
    }

    #[DataProvider('updateCases')]
    public function testCanUpdate(
        int         $actorId,
        AccessLevel $actorLevel,
        int         $targetId,
        AccessLevel $targetLevel,
        AccessLevel $requestedLevel,
        bool        $expected,
    ): void
    {
        $policy = new UserManagementPolicy();

        self::assertSame(
            $expected,
            $policy->canUpdate($actorId, $actorLevel, $targetId, $targetLevel, $requestedLevel),
        );
    }

    /** @return array<string, array{int, AccessLevel, int, AccessLevel, bool}> */
    public static function resetCases(): array
    {
        return [
            'moderator resets lower-level user' => [10, AccessLevel::MOD, 20, AccessLevel::FELLOW, true],
            'admin resets a moderator' => [10, AccessLevel::ADMIN, 20, AccessLevel::MOD, true],
            'actor cannot reset themself' => [10, AccessLevel::MOD, 10, AccessLevel::NOVICE, false],
            'actor cannot reset a same-level target' => [10, AccessLevel::MOD, 20, AccessLevel::MOD, false],
            'actor cannot reset a higher-level target' => [10, AccessLevel::MOD, 20, AccessLevel::ADMIN, false],
            'novice cannot reset another novice' => [10, AccessLevel::NOVICE, 20, AccessLevel::NOVICE, false],
        ];
    }

    #[DataProvider('resetCases')]
    public function testCanReset(
        int         $actorId,
        AccessLevel $actorLevel,
        int         $targetId,
        AccessLevel $targetLevel,
        bool        $expected,
    ): void
    {
        $policy = new UserManagementPolicy();

        self::assertSame(
            $expected,
            $policy->canReset($actorId, $actorLevel, $targetId, $targetLevel),
        );
    }
}

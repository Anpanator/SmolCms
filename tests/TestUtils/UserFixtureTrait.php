<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use DateTime;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;

/**
 * Builds user fixtures through UserService instead of raw SQL. Unit-level tests
 * can use newUserEntity() for an unsaved entity; functional tests use
 * createUserFixture() to persist it.
 */
trait UserFixtureTrait
{
    #[Autowire]
    private UserService $fixtureUserService;

    protected static function newUserEntity(
        ?int         $id,
        string       $loginName,
        string       $displayName,
        AccessLevel  $accessLevel = AccessLevel::NOVICE,
        string       $state = 'active',
        ?DateTime    $registerDate = null,
        string       $password = 'hashed-password',
    ): UserEntity
    {
        return new UserEntity(
            id: $id,
            loginName: $loginName,
            password: $password,
            displayName: $displayName,
            state: $state,
            registerDate: $registerDate ?? new DateTime('2026-10-20 12:00:00'),
            lastLoginDate: null,
            accessLevel: $accessLevel,
        );
    }

    protected function createUserFixture(
        string      $loginName,
        string      $displayName,
        AccessLevel $accessLevel = AccessLevel::NOVICE,
        string      $state = 'active',
        ?DateTime   $registerDate = null,
        string      $password = 'hashed-password',
    ): UserEntity
    {
        $user = self::newUserEntity(
            id: null,
            loginName: $loginName,
            displayName: $displayName,
            accessLevel: $accessLevel,
            state: $state,
            registerDate: $registerDate,
            password: $password,
        );
        $this->fixtureUserService->saveAsNew($user);
        return $user;
    }
}

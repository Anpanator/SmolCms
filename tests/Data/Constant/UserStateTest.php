<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Constant;

use SmolCms\Data\Constant\UserState;
use SmolCms\TestUtils\SimpleTestCase;

class UserStateTest extends SimpleTestCase
{
    public function testActiveStateIsMatchedByValue(): void
    {
        self::assertTrue(UserState::isActive('active'));
        self::assertFalse(UserState::isActive('disabled'));
        self::assertFalse(UserState::isActive('banned'));
        self::assertFalse(UserState::isActive('unknown'));
        self::assertFalse(UserState::isActive(''));
    }
}

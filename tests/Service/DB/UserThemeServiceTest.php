<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use InvalidArgumentException;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class UserThemeServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private UserService $userService;

    public function testThemeIsHydratedAndMissingOrLegacyValuesFallBackToLight(): void
    {
        $user = $this->createUserFixture('theme-hydration', 'Theme Hydration');
        self::assertSame('light', $user->getTheme());
        self::assertSame('light', $this->userService->findOneById($user->getId())?->getTheme());

        $user->setTheme('dark');
        $this->userService->update($user);
        self::assertSame('dark', $this->userService->findOneById($user->getId())?->getTheme());

        $row = [
            'id' => $user->getId(),
            'login_name' => $user->getLoginName(),
            'password' => $user->getPassword(),
            'display_name' => $user->getDisplayName(),
            'state' => $user->getState(),
            'register_date' => '2026-10-20 12:00:00',
            'last_login_date' => null,
            'access_level' => AccessLevel::NOVICE->value,
        ];
        $legacy = $this->userService->mapResultToEntity($row, UserEntity::class);
        self::assertInstanceOf(UserEntity::class, $legacy);
        self::assertSame('light', $legacy->getTheme());

        $invalid = $this->userService->mapResultToEntity([...$row, 'theme' => 'sepia'], UserEntity::class);
        self::assertInstanceOf(UserEntity::class, $invalid);
        self::assertSame('light', $invalid->getTheme());
    }

    public function testUpdateThemeIsTargetedAndPreservesConcurrentAccountChanges(): void
    {
        $user = $this->createUserFixture(
            'theme-targeted-update',
            'Original Name',
            password: 'original-password-hash',
        );
        $userId = IdTestUtils::requireId($user->getId());
        $concurrent = $this->userService->findOneById($userId);
        self::assertNotNull($concurrent);
        $concurrent->setDisplayName('Concurrent Name');
        $concurrent->setAccessLevel(AccessLevel::ADMIN);
        $concurrent->setState('disabled');
        $concurrent->setPassword('concurrent-password-hash');
        $this->userService->update($concurrent);

        self::assertTrue($this->userService->updateTheme($userId, 'dark'));
        self::assertTrue($this->userService->updateTheme($userId, 'dark'), 'selecting the current theme is idempotent');
        self::assertFalse($this->userService->updateTheme(PHP_INT_MAX, 'dark'));

        $updated = $this->userService->findOneById($userId);
        self::assertNotNull($updated);
        self::assertSame('dark', $updated->getTheme());
        self::assertSame('Concurrent Name', $updated->getDisplayName());
        self::assertSame(AccessLevel::ADMIN, $updated->getAccessLevel());
        self::assertSame('disabled', $updated->getState());
        self::assertSame('concurrent-password-hash', $updated->getPassword());

        try {
            $this->userService->updateTheme($userId, 'sepia');
            self::fail('The service must reject an unknown theme.');
        } catch (InvalidArgumentException) {
            self::assertSame('dark', $this->userService->findOneById($userId)?->getTheme());
        }
    }
}

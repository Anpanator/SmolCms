<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Service\Core\Authentication\PasswordService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\UserFixtureTrait;

class PasswordServiceTest extends SimpleTestCase
{
    use UserFixtureTrait;

    private PasswordService $service;
    #[Mock(UserService::class)]
    private UserService|MockObject $userService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new PasswordService($this->userService);
    }

    public function testHash_ReturnsVerifiableHash(): void
    {
        $this->userService
            ->expects($this->never())
            ->method('saveOrUpdate')
            ->seal();

        $password = 'test-password';
        $hash = $this->service->hash($password);

        $this->assertNotEmpty($hash);
        $this->assertTrue(password_verify($password, $hash));
    }

    public function testVerifyAndRehashIfNeeded_ReturnsTrueForCorrectPassword(): void
    {
        $this->userService
            ->expects($this->never())
            ->method('saveOrUpdate')
            ->seal();

        $password = 'correct-password';
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $user = self::newUserEntity(id: 1, loginName: 'user-1', displayName: 'User', password: $hash);

        $result = $this->service->verifyAndRehashIfNeeded($password, $user);

        $this->assertTrue($result);
    }

    public function testVerifyAndRehashIfNeeded_ReturnsFalseForWrongPassword(): void
    {
        $this->userService
            ->expects($this->never())
            ->method('saveOrUpdate')
            ->seal();

        $hash = password_hash('correct-password', PASSWORD_DEFAULT);
        $user = self::newUserEntity(id: 1, loginName: 'user-1', displayName: 'User', password: $hash);

        $result = $this->service->verifyAndRehashIfNeeded('wrong-password', $user);

        $this->assertFalse($result);
    }

    public function testVerifyDummy_AlwaysFailsButUsesTheDefaultBcryptCost(): void
    {
        $this->userService
            ->expects($this->never())
            ->method('saveOrUpdate');
        $reflection = new \ReflectionClass(PasswordService::class);
        $dummyHash = $reflection->getConstant('DUMMY_PASSWORD_HASH');
        self::assertIsString($dummyHash);

        $dummyInfo = password_get_info($dummyHash);
        $defaultInfo = password_get_info(password_hash('comparison', PASSWORD_DEFAULT));
        self::assertSame(PASSWORD_BCRYPT, $dummyInfo['algo']);
        self::assertSame($defaultInfo['options']['cost'] ?? null, $dummyInfo['options']['cost'] ?? null);

        self::assertFalse($this->service->verifyDummy('any-password'));
    }

    public function testVerifyAndRehashIfNeeded_RehashesWhenNeeded(): void
    {
        $password = 'test-password';
        $weakHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        $user = self::newUserEntity(id: 1, loginName: 'user-1', displayName: 'User', password: $weakHash);

        $this->userService
            ->expects($this->once())
            ->method('updatePassword')
            ->with(1, self::anything(), $weakHash)
            ->willReturn(true);
        $this->userService
            ->expects($this->never())
            ->method('saveOrUpdate')
            ->seal();

        $result = $this->service->verifyAndRehashIfNeeded($password, $user);

        $this->assertTrue($result);
        $this->assertNotSame($weakHash, $user->getPassword());
        $this->assertTrue(password_verify($password, $user->getPassword()));
    }
}

<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Service\Core\Authentication\AuthenticationService;
use SmolCms\Service\Core\Authentication\PasswordService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\UserFixtureTrait;

class AuthenticationServiceTest extends SimpleTestCase
{
    use UserFixtureTrait;

    private AuthenticationService $service;
    #[Mock(PasswordService::class)]
    private PasswordService|MockObject $passwordService;
    #[Stub(UserService::class)]
    private UserService|MockObject $userService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new AuthenticationService($this->passwordService);
    }

    public function testAuthenticate_ReturnsTrueOnValidPassword(): void
    {
        $password = 'correct-password';
        $user = self::newUserEntity(id: 1, loginName: 'user-1', displayName: 'User');

        $this->passwordService
            ->expects($this->once())
            ->method('verifyAndRehashIfNeeded')
            ->with($password, $user)
            ->willReturn(true)
            ->seal();

        $result = $this->service->authenticate($password, $user);

        $this->assertTrue($result, 'Authentication should succeed with the correct password.');
    }

    public function testAuthenticate_ReturnsFalseOnInvalidPassword(): void
    {
        $password = 'wrong-password';
        $user = self::newUserEntity(id: 1, loginName: 'user-1', displayName: 'User');

        $this->passwordService
            ->expects($this->once())
            ->method('verifyAndRehashIfNeeded')
            ->with($password, $user)
            ->willReturn(false)
            ->seal();

        $result = $this->service->authenticate($password, $user);

        $this->assertFalse($result, 'Authentication should fail with an incorrect password.');
    }

    public function testAuthenticateUnknownUser_PerformsARealBcryptVerification(): void
    {
        $this->passwordService
            ->expects($this->never())
            ->method('verifyDummy')
            ->seal();
        $service = new AuthenticationService(new PasswordService($this->userService));

        $startedAt = hrtime(true);
        $service->authenticateUnknownUser('wrong-password');
        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;

        // The dummy hash uses bcrypt cost 12 (about 0.15s here). A path that
        // returns without hashing finishes in well under a millisecond.
        self::assertGreaterThan(
            0.05,
            $elapsedSeconds,
            'The unknown-user path must spend time on a real bcrypt verification.',
        );
    }
}

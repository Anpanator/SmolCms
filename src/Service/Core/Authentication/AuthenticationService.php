<?php
declare(strict_types=1);

namespace SmolCms\Service\Core\Authentication;

use SensitiveParameter;
use SmolCms\Data\Persistence\UserEntity;

readonly class AuthenticationService
{
    public function __construct(private PasswordService $passwordService)
    {
    }

    public function authenticate(#[SensitiveParameter] string $password, UserEntity $user): bool
    {
        return $this->passwordService->verifyAndRehashIfNeeded($password, $user);
    }

    /**
     * Performs the same password verification work as a real failed login without a
     * user record. Call this on the unknown-login-name branch so both paths cost a
     * bcrypt comparison.
     */
    public function authenticateUnknownUser(#[SensitiveParameter] string $password): void
    {
        $this->passwordService->verifyDummy($password);
    }
}
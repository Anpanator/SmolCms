<?php
declare(strict_types=1);

namespace SmolCms\Service\Core\Authentication;

use SensitiveParameter;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\DB\UserService;

readonly class PasswordService
{
    /**
     * A real bcrypt hash at the current default cost. Verifying against it keeps the
     * timing of unknown-user logins close to a normal failed password check.
     */
    private const string DUMMY_PASSWORD_HASH = '$2y$12$zGEJVKipDN/1icq4M5DpGejQ4ovf.iUKA1J5lhCBFV5TPQFKryEdS';

    public function __construct(private UserService $userService)
    {
    }

    public function verifyDummy(#[SensitiveParameter] string $password): bool
    {
        return password_verify($password, self::DUMMY_PASSWORD_HASH);
    }

    public function hash(#[SensitiveParameter] string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public function verifyAndRehashIfNeeded(#[SensitiveParameter] string $password, UserEntity $user): bool
    {
        if (!password_verify($password, $user->getPassword())) {
            return false;
        }

        if (password_needs_rehash($user->getPassword(), PASSWORD_DEFAULT)) {
            $userId = $user->getId();
            if ($userId === null) {
                return false;
            }

            $newPasswordHash = $this->hash($password);
            if (!$this->userService->updatePassword($userId, $newPasswordHash, $user->getPassword())) {
                return false;
            }
            $user->setPassword($newPasswordHash);
        }

        return true;
    }
}

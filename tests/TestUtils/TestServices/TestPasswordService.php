<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use SensitiveParameter;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\Authentication\PasswordService;

final readonly class TestPasswordService extends PasswordService
{
    /**
     * Matches the reduced bcrypt cost used by hash() in tests, so unknown-user
     * and wrong-password logins stay comparably expensive.
     */
    private const string DUMMY_PASSWORD_HASH = '$2y$04$CKZHY3OnzOs1afr6li.0ceuAjNz3Tjsdeg3b/KesJ30NDDUd7y.2G';

    public function hash(#[SensitiveParameter] string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    public function verifyDummy(#[SensitiveParameter] string $password): bool
    {
        return password_verify($password, self::DUMMY_PASSWORD_HASH);
    }

    public function verifyAndRehashIfNeeded(#[SensitiveParameter] string $password, UserEntity $user): bool
    {
        if (!password_verify($password, $user->getPassword())) {
            return false;
        }

        return true;
    }
}

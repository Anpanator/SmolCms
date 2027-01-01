<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use DateTime;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Persistence\WebAuthnCredentialEntity;
use SmolCms\Service\DB\WebAuthnCredentialEntityService;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\TestUtils\Attributes\Autowire;

/**
 * Builds WebAuthn credential fixtures through WebAuthnCredentialEntityService.
 * Unit tests can use newWebAuthnCredentialEntity() for an unsaved entity;
 * functional tests use createWebAuthnCredentialFixture() to persist it.
 */
trait WebAuthnCredentialFixtureTrait
{
    #[Autowire]
    private WebAuthnCredentialEntityService $fixtureWebAuthnCredentialService;

    protected static function newWebAuthnCredentialEntity(
        ?int $id,
        int $userId,
        ?string $credentialId = null,
        ?string $credentialIdHash = null,
        string $publicKey = 'cHVibGljLWtleQ',
        int $algorithm = WebAuthnCredentialEntity::ALGORITHM_ES256,
        int $signCount = 0,
        string $name = 'Security key',
        ?string $transports = null,
        ?DateTime $createdAt = null,
        ?DateTime $lastUsedAt = null,
    ): WebAuthnCredentialEntity {
        $credentialId ??= bin2hex(random_bytes(16));
        return new WebAuthnCredentialEntity(
            id: $id,
            userId: $userId,
            credentialId: $credentialId,
            credentialIdHash: $credentialIdHash ?? hash('sha256', $credentialId),
            publicKey: $publicKey,
            algorithm: $algorithm,
            signCount: $signCount,
            name: $name,
            transports: $transports,
            createdAt: $createdAt ?? new DateTime('2026-12-30 10:00:00'),
            lastUsedAt: $lastUsedAt,
        );
    }

    protected function createWebAuthnCredentialFixture(
        int $userId,
        ?string $credentialId = null,
        ?string $credentialIdHash = null,
        string $publicKey = 'cHVibGljLWtleQ',
        int $algorithm = WebAuthnCredentialEntity::ALGORITHM_ES256,
        int $signCount = 0,
        string $name = 'Security key',
        ?string $transports = null,
        ?DateTime $createdAt = null,
        ?DateTime $lastUsedAt = null,
    ): WebAuthnCredentialEntity {
        $credential = self::newWebAuthnCredentialEntity(
            id: null,
            userId: $userId,
            credentialId: $credentialId,
            credentialIdHash: $credentialIdHash,
            publicKey: $publicKey,
            algorithm: $algorithm,
            signCount: $signCount,
            name: $name,
            transports: $transports,
            createdAt: $createdAt,
            lastUsedAt: $lastUsedAt,
        );
        $this->fixtureWebAuthnCredentialService->saveAsNew($credential);
        return $credential;
    }

    /**
     * Builds a credential fixture whose credential id, public key, and
     * algorithm match a WebAuthn test algorithm name (ES256 or RS256).
     */
    protected function createWebAuthnCredentialForAlgorithm(
        UserEntity|int $user,
        string $rawCredentialId,
        string $algorithm,
        int $signCount = 0,
        string $name = 'Security key',
        ?string $transports = 'usb',
        ?DateTime $createdAt = null,
    ): WebAuthnCredentialEntity {
        $userId = $user instanceof UserEntity
            ? IdTestUtils::requireId($user->getId())
            : $user;
        return $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode($rawCredentialId),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url($algorithm),
            algorithm: $algorithm === 'ES256'
                ? WebAuthnCredentialEntity::ALGORITHM_ES256
                : WebAuthnCredentialEntity::ALGORITHM_RS256,
            signCount: $signCount,
            name: $name,
            transports: $transports,
            createdAt: $createdAt ?? new DateTime('2026-12-30 09:00:00'),
        );
    }
}

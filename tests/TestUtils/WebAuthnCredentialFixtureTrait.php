<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use DateTime;
use SmolCms\Data\Persistence\WebAuthnCredentialEntity;
use SmolCms\Service\DB\WebAuthnCredentialEntityService;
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
}

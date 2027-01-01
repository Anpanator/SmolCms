<?php

declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use DateTime;
use SensitiveParameter;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity(table: 'user_webauthn_credential')]
class WebAuthnCredentialEntity
{
    public const int ALGORITHM_ES256 = -7;
    public const int ALGORITHM_RS256 = -257;

    public function __construct(
        #[Id]
        private ?int $id,
        private int $userId,
        #[SensitiveParameter]
        private string $credentialId,
        #[SensitiveParameter]
        private string $credentialIdHash,
        #[SensitiveParameter]
        private string $publicKey,
        private int $algorithm,
        private int $signCount,
        private string $name,
        private ?string $transports,
        private DateTime $createdAt,
        private ?DateTime $lastUsedAt,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function setUserId(int $userId): void
    {
        $this->userId = $userId;
    }

    public function getCredentialId(): string
    {
        return $this->credentialId;
    }

    public function setCredentialId(#[SensitiveParameter] string $credentialId): void
    {
        $this->credentialId = $credentialId;
    }

    public function getCredentialIdHash(): string
    {
        return $this->credentialIdHash;
    }

    public function setCredentialIdHash(#[SensitiveParameter] string $credentialIdHash): void
    {
        $this->credentialIdHash = $credentialIdHash;
    }

    public function getPublicKey(): string
    {
        return $this->publicKey;
    }

    public function setPublicKey(#[SensitiveParameter] string $publicKey): void
    {
        $this->publicKey = $publicKey;
    }

    public function getAlgorithm(): int
    {
        return $this->algorithm;
    }

    public function setAlgorithm(int $algorithm): void
    {
        $this->algorithm = $algorithm;
    }

    public function getSignCount(): int
    {
        return $this->signCount;
    }

    public function setSignCount(int $signCount): void
    {
        $this->signCount = $signCount;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getTransports(): ?string
    {
        return $this->transports;
    }

    public function setTransports(?string $transports): void
    {
        $this->transports = $transports;
    }

    public function getCreatedAt(): DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTime $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function getLastUsedAt(): ?DateTime
    {
        return $this->lastUsedAt;
    }

    public function setLastUsedAt(?DateTime $lastUsedAt): void
    {
        $this->lastUsedAt = $lastUsedAt;
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use DateTime;
use SensitiveParameter;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity('webauthn_challenge_claim')]
class WebAuthnChallengeClaimEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $sessionRowId,
        #[SensitiveParameter]
        private string $challengeHash,
        private string $ceremony,
        private int $expiresAt,
        private DateTime $claimedAt,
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

    public function getSessionRowId(): int
    {
        return $this->sessionRowId;
    }

    public function getChallengeHash(): string
    {
        return $this->challengeHash;
    }

    public function getCeremony(): string
    {
        return $this->ceremony;
    }

    public function getExpiresAt(): int
    {
        return $this->expiresAt;
    }

    public function getClaimedAt(): DateTime
    {
        return $this->claimedAt;
    }
}

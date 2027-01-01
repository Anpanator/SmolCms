<?php

declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use DateTime;
use SensitiveParameter;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

#[Entity('webauthn_assertion_claim')]
class WebAuthnAssertionClaimEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $credentialId,
        #[SensitiveParameter]
        private string $assertionHash,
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

    public function getCredentialId(): int
    {
        return $this->credentialId;
    }

    public function getAssertionHash(): string
    {
        return $this->assertionHash;
    }

    public function getClaimedAt(): DateTime
    {
        return $this->claimedAt;
    }
}

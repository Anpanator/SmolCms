<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/** Parsed WebAuthn authenticator data. */
readonly class AuthenticatorData
{
    public function __construct(
        public string $rpIdHash,
        public int $flags,
        public int $signCount,
        #[SensitiveParameter] public ?AttestedCredentialData $attestedCredentialData,
    ) {
    }

    public function isUserPresent(): bool
    {
        return ($this->flags & 0x01) !== 0;
    }

    public function isUserVerified(): bool
    {
        return ($this->flags & 0x02) !== 0;
    }

    public function isBackupEligible(): bool
    {
        return ($this->flags & 0x04) !== 0;
    }

    public function isBackedUp(): bool
    {
        return ($this->flags & 0x08) !== 0;
    }

    public function hasAttestedCredentialData(): bool
    {
        return ($this->flags & 0x40) !== 0;
    }

    public function hasExtensions(): bool
    {
        return ($this->flags & 0x80) !== 0;
    }
}

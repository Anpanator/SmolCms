<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

/** Stored credential data required to verify an assertion. */
readonly class StoredWebAuthnCredential
{
    public function __construct(
        public string $credentialId,
        public WebAuthnPublicKey $publicKey,
        public int $signCount,
    ) {
    }
}

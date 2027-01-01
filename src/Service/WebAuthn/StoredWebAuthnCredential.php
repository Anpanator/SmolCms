<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/** Stored credential data required to verify an assertion. */
readonly class StoredWebAuthnCredential
{
    public function __construct(
        #[SensitiveParameter] public string $credentialId,
        #[SensitiveParameter] public WebAuthnPublicKey $publicKey,
        public int $signCount,
    ) {
    }
}

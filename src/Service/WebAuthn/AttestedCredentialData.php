<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/** Credential data embedded in attested authenticator data. */
readonly class AttestedCredentialData
{
    public function __construct(
        public string $aaguid,
        #[SensitiveParameter] public string $credentialId,
        #[SensitiveParameter] public WebAuthnPublicKey $publicKey,
    ) {
    }
}

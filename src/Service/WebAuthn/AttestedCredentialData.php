<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

/** Credential data embedded in attested authenticator data. */
readonly class AttestedCredentialData
{
    public function __construct(
        public string $aaguid,
        public string $credentialId,
        public WebAuthnPublicKey $publicKey,
    ) {
    }
}

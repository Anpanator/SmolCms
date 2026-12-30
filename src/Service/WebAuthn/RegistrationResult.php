<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

/**
 * Verified registration data: credential ID as canonical base64url, canonical
 * public key, initial sign count, and optional transports.
 *
 * @param list<string>|null $transports
 */
readonly class RegistrationResult
{
    public function __construct(
        public string $credentialId,
        public WebAuthnPublicKey $publicKey,
        public int $signCount,
        public ?array $transports,
    ) {
    }

    public function algorithm(): WebAuthnAlgorithm
    {
        return $this->publicKey->algorithm;
    }

    public function spkiBase64Url(): string
    {
        return $this->publicKey->spkiBase64Url;
    }
}

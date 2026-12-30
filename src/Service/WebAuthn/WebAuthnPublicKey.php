<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/**
 * Canonical public-key representation: the COSE algorithm plus the SPKI DER
 * public key encoded as unpadded base64url for storage and verification.
 */
readonly class WebAuthnPublicKey
{
    public function __construct(
        public WebAuthnAlgorithm $algorithm,
        #[SensitiveParameter] public string $spkiBase64Url,
    ) {
        if ($spkiBase64Url === ''
            || strlen($spkiBase64Url) > Base64Url::maxEncodedLength(WebAuthnLimits::MAX_SPKI_BYTES)) {
            throw new WebAuthnException('Invalid WebAuthn public key.');
        }
        $der = Base64Url::decode($spkiBase64Url);
        if ($der === '' || strlen($der) > WebAuthnLimits::MAX_SPKI_BYTES) {
            throw new WebAuthnException('Invalid WebAuthn public key.');
        }
    }

    public static function fromStored(
        int $algorithm,
        #[SensitiveParameter] string $spkiBase64Url,
    ): self {
        $resolvedAlgorithm = WebAuthnAlgorithm::tryFrom($algorithm)
            ?? throw new WebAuthnException('Unsupported WebAuthn algorithm.');
        return new self($resolvedAlgorithm, $spkiBase64Url);
    }

    public function spkiDer(): string
    {
        return Base64Url::decode($this->spkiBase64Url);
    }
}

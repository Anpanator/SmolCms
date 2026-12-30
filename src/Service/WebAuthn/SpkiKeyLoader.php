<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use OpenSSLAsymmetricKey;
use SensitiveParameter;

/**
 * Loads canonical SPKI DER public keys through OpenSSL and checks that the
 * key type matches the declared WebAuthn algorithm. Failures are reported
 * as safe WebAuthn exceptions without key details.
 */
final class SpkiKeyLoader
{
    public function load(#[SensitiveParameter] WebAuthnPublicKey $key): OpenSSLAsymmetricKey
    {
        if ($key->spkiBase64Url === ''
            || strlen($key->spkiBase64Url) > Base64Url::maxEncodedLength(WebAuthnLimits::MAX_SPKI_BYTES)) {
            throw new WebAuthnException('Invalid WebAuthn public key.');
        }
        $der = Base64Url::decode($key->spkiBase64Url);
        return $this->loadDer($der, $key->algorithm);
    }

    public function loadDer(
        #[SensitiveParameter] string $der,
        WebAuthnAlgorithm $algorithm,
    ): OpenSSLAsymmetricKey {
        if ($der === '' || strlen($der) > WebAuthnLimits::MAX_SPKI_BYTES) {
            throw new WebAuthnException('Invalid WebAuthn public key.');
        }

        $encodedKey = $der
            |> base64_encode(...)
            |> chunk_split(?, 64, "\n");
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . $encodedKey
            . "-----END PUBLIC KEY-----\n";
        $publicKey = openssl_pkey_get_public($pem);
        if ($publicKey === false) {
            throw new WebAuthnException('Invalid WebAuthn public key.');
        }
        $details = openssl_pkey_get_details($publicKey);
        if (!is_array($details)) {
            throw new WebAuthnException('Invalid WebAuthn public key.');
        }

        if ($algorithm === WebAuthnAlgorithm::ES256) {
            $curveName = $details['ec']['curve_name'] ?? null;
            if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || $curveName !== 'prime256v1') {
                throw new WebAuthnException('WebAuthn public key does not match ES256.');
            }
            return $publicKey;
        }

        $bits = $details['bits'] ?? null;
        if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || !is_int($bits)
            || $bits < WebAuthnLimits::MIN_RSA_KEY_BITS
            || $bits > WebAuthnLimits::MAX_RSA_KEY_BITS) {
            throw new WebAuthnException('WebAuthn public key does not match RS256.');
        }
        return $publicKey;
    }
}

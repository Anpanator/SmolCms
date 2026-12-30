<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use JsonException;
use SensitiveParameter;

/**
 * Self-contained WebAuthn ceremonial verification supporting registration
 * attestation "none" and assertion with ES256 (P-256 ECDSA DER) or RS256
 * (RSA PKCS#1 v1.5 SHA-256) public keys.
 */
final readonly class WebAuthnVerifier
{
    private const string REGISTRATION_TYPE = 'webauthn.create';
    private const string ASSERTION_TYPE = 'webauthn.get';
    private const array ALLOWED_TRANSPORTS = [
        'usb',
        'nfc',
        'ble',
        'smart-card',
        'hybrid',
        'internal',
    ];

    public function __construct(
        private CborDecoder $cborDecoder = new CborDecoder(),
        private AuthenticatorDataParser $authenticatorDataParser = new AuthenticatorDataParser(),
        private SpkiKeyLoader $spkiKeyLoader = new SpkiKeyLoader(),
    ) {
    }

    /**
     * Verifies a registration response against the expected base64url
     * challenge, exact origin, and relying party ID.
     */
    public function verifyRegistration(
        #[SensitiveParameter] string $expectedChallenge,
        string $expectedOrigin,
        string $expectedRpId,
        #[SensitiveParameter] RegistrationResponse $response,
    ): RegistrationResult {
        $expectedChallengeBytes = $this->validateExpectedContext(
            $expectedChallenge,
            $expectedOrigin,
            $expectedRpId,
        );
        $credentialId = $this->decodeBoundedField(
            $response->credentialId,
            WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES,
            'credential id',
        );
        $clientDataJson = $this->decodeBoundedField(
            $response->clientDataJson,
            WebAuthnLimits::MAX_CLIENT_DATA_BYTES,
            'client data',
        );
        $this->validateClientData(
            $clientDataJson,
            self::REGISTRATION_TYPE,
            $expectedChallengeBytes,
            $expectedOrigin,
        );

        $attestationObject = $this->decodeBoundedField(
            $response->attestationObject,
            WebAuthnLimits::MAX_ATTESTATION_OBJECT_BYTES,
            'attestation object',
        );
        $authenticatorData = $attestationObject
            |> $this->extractAuthenticatorData(...)
            |> $this->authenticatorDataParser->parse(...);

        $expectedRpIdHash = $expectedRpId |> hash('sha256', ?, true);
        if (!hash_equals($expectedRpIdHash, $authenticatorData->rpIdHash)) {
            throw new WebAuthnException('WebAuthn relying party ID hash mismatch.');
        }
        if (!$authenticatorData->isUserPresent()) {
            throw new WebAuthnException('WebAuthn user presence is required.');
        }
        if (!$authenticatorData->hasAttestedCredentialData()
            || $authenticatorData->attestedCredentialData === null) {
            throw new WebAuthnException('WebAuthn attested credential data is required.');
        }
        $attestedCredential = $authenticatorData->attestedCredentialData;
        if (!hash_equals($credentialId, $attestedCredential->credentialId)) {
            throw new WebAuthnException('WebAuthn credential ID does not match the response.');
        }

        return new RegistrationResult(
            Base64Url::encode($attestedCredential->credentialId),
            $attestedCredential->publicKey,
            $authenticatorData->signCount,
            $this->validateTransports($response->transports),
        );
    }

    /**
     * Verifies an assertion against the expected base64url challenge, exact
     * origin, relying party ID, and stored credential, returning the counter
     * to persist.
     */
    public function verifyAssertion(
        #[SensitiveParameter] string $expectedChallenge,
        string $expectedOrigin,
        string $expectedRpId,
        #[SensitiveParameter] AssertionResponse $response,
        #[SensitiveParameter] StoredWebAuthnCredential $credential,
    ): AssertionResult {
        $expectedChallengeBytes = $this->validateExpectedContext(
            $expectedChallenge,
            $expectedOrigin,
            $expectedRpId,
        );
        $storedCredentialId = $this->decodeBoundedField(
            $credential->credentialId,
            WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES,
            'stored credential id',
        );
        $responseCredentialId = $this->decodeBoundedField(
            $response->credentialId,
            WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES,
            'credential id',
        );
        if (!hash_equals($storedCredentialId, $responseCredentialId)) {
            throw new WebAuthnException('WebAuthn credential ID mismatch.');
        }
        if ($credential->signCount < 0 || $credential->signCount > 4294967295) {
            throw new WebAuthnException('Invalid stored WebAuthn sign count.');
        }

        $clientDataJson = $this->decodeBoundedField(
            $response->clientDataJson,
            WebAuthnLimits::MAX_CLIENT_DATA_BYTES,
            'client data',
        );
        $this->validateClientData(
            $clientDataJson,
            self::ASSERTION_TYPE,
            $expectedChallengeBytes,
            $expectedOrigin,
        );

        $authenticatorDataBytes = $this->decodeBoundedField(
            $response->authenticatorData,
            WebAuthnLimits::MAX_AUTHENTICATOR_DATA_BYTES,
            'authenticator data',
        );
        $authenticatorData = $this->authenticatorDataParser->parse($authenticatorDataBytes);
        $expectedRpIdHash = $expectedRpId |> hash('sha256', ?, true);
        if (!hash_equals($expectedRpIdHash, $authenticatorData->rpIdHash)) {
            throw new WebAuthnException('WebAuthn relying party ID hash mismatch.');
        }
        if (!$authenticatorData->isUserPresent()) {
            throw new WebAuthnException('WebAuthn user presence is required.');
        }
        if ($authenticatorData->hasAttestedCredentialData()) {
            throw new WebAuthnException('WebAuthn assertion must not contain attested credential data.');
        }

        $signature = $this->decodeBoundedField(
            $response->signature,
            WebAuthnLimits::MAX_SIGNATURE_BYTES,
            'signature',
        );
        $clientDataHash = $clientDataJson |> hash('sha256', ?, true);
        $signedData = $authenticatorDataBytes . $clientDataHash;
        $this->verifySignature($credential->publicKey, $signedData, $signature);

        $assertedCounter = $authenticatorData->signCount;
        if ($credential->signCount !== 0 || $assertedCounter !== 0) {
            if ($assertedCounter <= $credential->signCount) {
                throw new WebAuthnException('WebAuthn sign counter replay detected.');
            }
        }

        return new AssertionResult($assertedCounter, $authenticatorData->isUserVerified());
    }

    private function validateExpectedContext(
        #[SensitiveParameter] string $expectedChallenge,
        string $expectedOrigin,
        string $expectedRpId,
    ): string {
        if ($expectedChallenge === ''
            || strlen($expectedChallenge) > Base64Url::maxEncodedLength(WebAuthnLimits::MAX_CHALLENGE_BYTES)) {
            throw new WebAuthnException('Invalid expected WebAuthn challenge.');
        }
        $challengeBytes = Base64Url::decode($expectedChallenge);
        if ($challengeBytes === '' || strlen($challengeBytes) > WebAuthnLimits::MAX_CHALLENGE_BYTES) {
            throw new WebAuthnException('Invalid expected WebAuthn challenge.');
        }
        if ($expectedOrigin === ''
            || strlen($expectedOrigin) > WebAuthnLimits::MAX_ORIGIN_BYTES
            || !mb_check_encoding($expectedOrigin, 'UTF-8')) {
            throw new WebAuthnException('Invalid expected WebAuthn origin.');
        }
        if ($expectedRpId === ''
            || strlen($expectedRpId) > WebAuthnLimits::MAX_RP_ID_BYTES
            || !mb_check_encoding($expectedRpId, 'UTF-8')) {
            throw new WebAuthnException('Invalid expected WebAuthn relying party ID.');
        }
        return $challengeBytes;
    }

    private function decodeBoundedField(
        #[SensitiveParameter] string $encodedBase64Url,
        int $maxBytes,
        string $fieldName,
    ): string {
        if ($encodedBase64Url === '') {
            throw new WebAuthnException("Missing WebAuthn {$fieldName}.");
        }
        if (strlen($encodedBase64Url) > Base64Url::maxEncodedLength($maxBytes)) {
            throw new WebAuthnException("WebAuthn {$fieldName} exceeds the maximum size.");
        }
        $decoded = Base64Url::decode($encodedBase64Url);
        if (strlen($decoded) > $maxBytes) {
            throw new WebAuthnException("WebAuthn {$fieldName} exceeds the maximum size.");
        }
        return $decoded;
    }

    private function validateClientData(
        #[SensitiveParameter] string $clientDataJson,
        string $expectedType,
        #[SensitiveParameter] string $expectedChallengeBytes,
        string $expectedOrigin,
    ): void {
        try {
            $clientData = json_decode($clientDataJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new WebAuthnException('Invalid WebAuthn client data JSON.');
        }
        if (!is_array($clientData)) {
            throw new WebAuthnException('Invalid WebAuthn client data JSON.');
        }

        $type = $clientData['type'] ?? null;
        if (!is_string($type) || !hash_equals($expectedType, $type)) {
            throw new WebAuthnException('Unexpected WebAuthn client data type.');
        }
        $challenge = $clientData['challenge'] ?? null;
        if (!is_string($challenge)) {
            throw new WebAuthnException('Missing WebAuthn client challenge.');
        }
        $challengeBytes = $this->decodeBoundedField(
            $challenge,
            WebAuthnLimits::MAX_CHALLENGE_BYTES,
            'challenge',
        );
        if (!hash_equals($expectedChallengeBytes, $challengeBytes)) {
            throw new WebAuthnException('WebAuthn challenge mismatch.');
        }
        $origin = $clientData['origin'] ?? null;
        if (!is_string($origin) || !hash_equals($expectedOrigin, $origin)) {
            throw new WebAuthnException('WebAuthn origin mismatch.');
        }
        if (array_key_exists('crossOrigin', $clientData)) {
            $crossOrigin = $clientData['crossOrigin'];
            if (!is_bool($crossOrigin)) {
                throw new WebAuthnException('Invalid WebAuthn crossOrigin value.');
            }
            if ($crossOrigin) {
                throw new WebAuthnException('Cross-origin WebAuthn ceremonies are not accepted.');
            }
        }
    }

    private function extractAuthenticatorData(
        #[SensitiveParameter] string $attestationObject,
    ): string {
        $decoded = $this->cborDecoder->decodeMap($attestationObject);
        $fields = [];
        foreach ($decoded->mapEntries() as $entry) {
            if (!$entry->key->isTextString()) {
                throw new WebAuthnException('Invalid WebAuthn attestation object structure.');
            }
            $label = $entry->key->stringValue();
            if (!in_array($label, ['fmt', 'attStmt', 'authData'], true)
                || array_key_exists($label, $fields)) {
                throw new WebAuthnException('Invalid WebAuthn attestation object structure.');
            }
            $fields[$label] = $entry->value;
        }
        if (count($fields) !== 3
            || !array_key_exists('fmt', $fields)
            || !array_key_exists('attStmt', $fields)
            || !array_key_exists('authData', $fields)) {
            throw new WebAuthnException('Invalid WebAuthn attestation object structure.');
        }

        $formatValue = $fields['fmt'];
        if (!$formatValue->isTextString()) {
            throw new WebAuthnException('Invalid WebAuthn attestation format.');
        }
        $format = $formatValue->stringValue();
        if ($format === '' || strlen($format) > WebAuthnLimits::MAX_ATTESTATION_FORMAT_BYTES) {
            throw new WebAuthnException('Invalid WebAuthn attestation format.');
        }
        $statement = $fields['attStmt'];
        if (!$statement->isMap()) {
            throw new WebAuthnException('Invalid WebAuthn attestation statement structure.');
        }
        foreach ($statement->mapEntries() as $entry) {
            if (!$entry->key->isTextString()) {
                throw new WebAuthnException('Invalid WebAuthn attestation statement structure.');
            }
        }
        $authenticatorData = $fields['authData'];
        if (!$authenticatorData->isByteString()) {
            throw new WebAuthnException('Invalid WebAuthn authenticator data field.');
        }
        $authenticatorDataValue = $authenticatorData->stringValue();
        if ($authenticatorDataValue === '') {
            throw new WebAuthnException('Invalid WebAuthn authenticator data field.');
        }
        return $authenticatorDataValue;
    }

    /**
     * @param list<string>|null $transports
     * @return list<string>|null
     */
    private function validateTransports(?array $transports): ?array
    {
        if ($transports === null || $transports === []) {
            return null;
        }
        if (!array_is_list($transports) || count($transports) > WebAuthnLimits::MAX_TRANSPORTS) {
            throw new WebAuthnException('Invalid WebAuthn transports.');
        }

        $seen = [];
        $normalized = [];
        foreach ($transports as $transport) {
            if (!is_string($transport) || !in_array($transport, self::ALLOWED_TRANSPORTS, true)) {
                throw new WebAuthnException('Unsupported WebAuthn transport.');
            }
            if (array_key_exists($transport, $seen)) {
                throw new WebAuthnException('Duplicate WebAuthn transport.');
            }
            $seen[$transport] = true;
            $normalized[] = $transport;
        }
        return $normalized;
    }

    private function verifySignature(
        #[SensitiveParameter] WebAuthnPublicKey $publicKey,
        #[SensitiveParameter] string $signedData,
        #[SensitiveParameter] string $signature,
    ): void {
        $openSslKey = $this->spkiKeyLoader->load($publicKey);
        if ($publicKey->algorithm === WebAuthnAlgorithm::ES256) {
            if (!$this->isStrictDerEcdsaSignature($signature)) {
                throw new WebAuthnException('Invalid WebAuthn assertion signature.');
            }
        } else {
            $details = openssl_pkey_get_details($openSslKey);
            $bits = is_array($details) ? ($details['bits'] ?? null) : null;
            if (!is_int($bits) || strlen($signature) !== intdiv($bits + 7, 8)) {
                throw new WebAuthnException('Invalid WebAuthn assertion signature.');
            }
        }

        if (openssl_verify($signedData, $signature, $openSslKey, OPENSSL_ALGO_SHA256) !== 1) {
            throw new WebAuthnException('Invalid WebAuthn assertion signature.');
        }
    }

    private function isStrictDerEcdsaSignature(#[SensitiveParameter] string $signature): bool
    {
        $length = strlen($signature);
        if ($length < 8 || $length > 72) {
            return false;
        }
        $offset = 0;
        if (ord($signature[$offset]) !== 0x30) {
            return false;
        }
        $offset++;
        if ($offset >= $length) {
            return false;
        }
        $sequenceLength = ord($signature[$offset]);
        $offset++;
        if ($sequenceLength >= 0x80 || $offset + $sequenceLength !== $length) {
            return false;
        }

        for ($index = 0; $index < 2; $index++) {
            if ($offset >= $length || ord($signature[$offset]) !== 0x02) {
                return false;
            }
            $offset++;
            if ($offset >= $length) {
                return false;
            }
            $integerLength = ord($signature[$offset]);
            $offset++;
            if ($integerLength < 1
                || $integerLength > 33
                || $integerLength >= 0x80
                || $offset + $integerLength > $length) {
                return false;
            }
            if ((ord($signature[$offset]) & 0x80) !== 0) {
                return false;
            }
            if ($integerLength > 1
                && $signature[$offset] === "\x00"
                && (ord($signature[$offset + 1]) & 0x80) === 0) {
                return false;
            }
            if ($integerLength === 1 && ord($signature[$offset]) === 0) {
                return false;
            }
            $offset += $integerLength;
        }
        return $offset === $length;
    }
}

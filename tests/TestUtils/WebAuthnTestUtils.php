<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use OpenSSLAsymmetricKey;
use RuntimeException;
use SmolCms\Service\WebAuthn\AssertionResponse;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\CborMapEntry;
use SmolCms\Service\WebAuthn\CborValue;
use SmolCms\Service\WebAuthn\RegistrationResponse;

/**
 * Deterministic WebAuthn fixtures built from embedded OpenSSL P-256 and RSA
 * private keys, plus a small CBOR encoder for authenticator/attestation data.
 */
final class WebAuthnTestUtils
{
    public const string RP_ID = 'localhost';
    public const string ORIGIN = 'https://localhost:8443';
    public const string CREDENTIAL_ID = 'credential-id-1';
    public const string AAGUID = '00112233445566778899aabbccddeeff';

    private const string EC_PRIVATE_KEY_PEM = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgKPKxrA37WDI/cwKQ
464yXNJjFEgVWkqROuJh7sFo0BWhRANCAATmXZ31kcJ+B1DEyK7LNsT/+i8R1cQl
4CHcPUAdD5Z1S00FKe28lqAezyXCcOPG+ZCOJsG58Ycv77qlKarERJ4f
-----END PRIVATE KEY-----
PEM;

    private const string RSA_PRIVATE_KEY_PEM = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIIEvgIBADANBgkqhkiG9w0BAQEFAASCBKgwggSkAgEAAoIBAQDrCszDpPjokOPz
uxmu2ECUn0YAyFhRCbOSwKVbzr5/sGulFydHtXYLH+FqAm+58OOZRSVGt9wKQ2jW
ZHG4YcIMWyJKxIFqdEvn8iRz/ZqCQNy+x/VYgmOhFLInLmm3IXLP6I3km4cjeTI9
aSTDDgZCJbOa8eg9f9gX6XjDQAx1bzndEBhm5GhUVRLjHTKhGS+TaqBsnXCG55RX
QpXc8c3vN0dTlkRv/+V/RWe8bB07cBCUTsBBUQx1steCU1mF2v6L1McUB3UqGr4L
m7rteLSl9zUh93DbsiZuvl8YuyYJpuq1zpz96p8iMZ/z+5U1D8BSmCmrASxTQ+Me
klqVV9vTAgMBAAECggEAa5Y1dWZ50wajeSjPEEQHh6BCTFBocKu2qXmKF3SSqWMp
Wte20LGkt2Hf7gTwfFXh8IIAlpbJX19MyToP/dytlLdQgpXhQUe7iQ/DFN7kTzP+
d0uTJ/EDRrPw+lNZ64whgD6MWLTCToAG+ao7vBca0UNtq4KIkkIHOabSctlJ+qRO
z43BFhiRirbJa9g40UFtu125GOiNRyCk2yx1TmGPJsP2xAnIGWWcgOWnCE/L3sxY
2iPw0SKMKCXEaK8hSyQaKdaiiw303KPjrz6zJ5CqAnB75wlOYAya9mPWSVEniDVw
yPGT9Kt9eLXtHoCiELbIpLoWITTibDfRYtRzyuVujQKBgQD90E3pwENxFENYvrDj
jiFcvE+M1r0Rl1U4jl3Bhl4ziE9RjBpFL2oFN+gfrUgcVsDSdb1ksvg3Ge02U2jB
ll8mQc07uknFayBr7B7LjPzm7RVdFujOEAgTrrd0xtMY80RBQwSm+0clccQJJxcA
jYX2UL62Mam5YcBeu3DxqrJ3hwKBgQDtERoF9pSLM7FHBDcnrIW+kNfrnuh9N2JL
6dtquLLq4HfxABRxaCiyLegm5spLiHQ+Q7vtvRvg6Vobp+ulyaik/110Z+pg5tqb
SCKj5L3KTsyQ+358Aa/+3dHwxBE8gI7zwdEkm1Z+z94JHW2YCP2lBq103MxVtcv0
f4yfZ+t0VQKBgQDYZfVHyoi1rJUO4OZn3RJMwrEAX0Wr7d7W7Wq6SRmfziPyXwU2
34oBEP1zpIXKw5x606+6X2yJbi11GABErTRKpeeZeObUztVBrntDCN3G9XQ1fgbX
SYvZXClGAw6QQzh6e+1HgQ3Tuv9s3ksaSY9hxs4TAJy4VcNyAVX2dZbbmQKBgQDp
oV//HnpYEVKVhV8B13FbVA2nJM1Eke9qlwbpTyrsdNlfhk+fUCJDLyDKLcqR0+GT
d1devW8bIX3vIXcHxQxRx2UHkl2WsAwi2l1hHc248h2CiIenmFYlG+CJogDGmn/H
VGxT4k7E3QCaBQl7uuiV2VXahLtPgMGGrKkec+DEnQKBgELLxz+1QY+NkX1MHzWk
FFZr0RQw3TPWAGDOsAdquVgo5dvNDBymXUx/djpDM4JBo5Dlvns0yosnGzHjYbIf
IAvLiLtLScZViCFe0AND2ruR/cBs+t9/vO3dy0ACFTIst+q0IMHYYKg9o2xHez00
Ahb8nHmgBGXRTus0mkT4m6lF
-----END PRIVATE KEY-----
PEM;

    private function __construct()
    {
    }

    public static function ecPrivateKey(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_private(self::EC_PRIVATE_KEY_PEM);
        if ($key === false) {
            throw new RuntimeException('Embedded EC private key could not be loaded.');
        }
        return $key;
    }

    public static function rsaPrivateKey(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_private(self::RSA_PRIVATE_KEY_PEM);
        if ($key === false) {
            throw new RuntimeException('Embedded RSA private key could not be loaded.');
        }
        return $key;
    }

    public static function privateKey(string $algorithm): OpenSSLAsymmetricKey
    {
        return match ($algorithm) {
            'ES256' => self::ecPrivateKey(),
            'RS256' => self::rsaPrivateKey(),
            default => throw new RuntimeException("Unsupported test algorithm: {$algorithm}"),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public static function publicKeyDetails(string $algorithm): array
    {
        $details = openssl_pkey_get_details(self::privateKey($algorithm));
        if (!is_array($details)) {
            throw new RuntimeException('Embedded private key has no details.');
        }
        return $details;
    }

    public static function expectedSpkiDer(string $algorithm): string
    {
        return self::pemToDer((string)self::publicKeyDetails($algorithm)['key']);
    }

    public static function expectedSpkiBase64Url(string $algorithm): string
    {
        return Base64Url::encode(self::expectedSpkiDer($algorithm));
    }

    public static function pemToDer(string $pem): string
    {
        $lines = explode("\n", trim($pem));
        $encoded = implode('', array_slice($lines, 1, -1));
        $der = base64_decode($encoded, true);
        if ($der === false) {
            throw new RuntimeException('Invalid PEM encoding.');
        }
        return $der;
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function coseKeyMap(string $algorithm): array
    {
        if ($algorithm === 'ES256') {
            $details = self::publicKeyDetails($algorithm);
            return [
                1 => 2,
                3 => -7,
                -1 => 1,
                -2 => $details['ec']['x'],
                -3 => $details['ec']['y'],
            ];
        }
        if ($algorithm === 'RS256') {
            $details = self::publicKeyDetails($algorithm);
            return [
                1 => 3,
                3 => -257,
                -1 => $details['rsa']['n'],
                -2 => $details['rsa']['e'],
            ];
        }
        throw new RuntimeException("Unsupported test algorithm: {$algorithm}");
    }

    public static function coseKeyBytes(string $algorithm): string
    {
        $map = self::coseKeyMap($algorithm);
        $pairs = [];
        foreach ($map as $label => $value) {
            $encodedKey = self::encodeCborInt($label);
            $encodedValue = is_int($value)
                ? self::encodeCborInt($value)
                : self::encodeCborBytes($value);
            $pairs[] = [$encodedKey, $encodedValue];
        }
        return self::encodeCborMap($pairs);
    }

    public static function coseKeyValue(string $algorithm): CborValue
    {
        return self::cborMapFromArray(self::coseKeyMap($algorithm));
    }

    /**
     * @param array<array-key, mixed> $map
     */
    public static function cborMapFromArray(array $map): CborValue
    {
        $entries = [];
        foreach ($map as $label => $value) {
            $key = is_int($label)
                ? CborValue::integer($label)
                : CborValue::textString((string)$label);
            $cborValue = $value instanceof CborValue
                ? $value
                : (is_int($value)
                    ? CborValue::integer($value)
                    : CborValue::byteString((string)$value));
            $entries[] = new CborMapEntry($key, $cborValue);
        }
        return CborValue::map($entries);
    }

    public static function encodeCborInt(int $value): string
    {
        if ($value >= 0) {
            return self::encodeCborHead(0, $value);
        }
        return self::encodeCborHead(1, -1 - $value);
    }

    public static function encodeCborBytes(string $bytes): string
    {
        return self::encodeCborHead(2, strlen($bytes)) . $bytes;
    }

    public static function encodeCborText(string $text): string
    {
        return self::encodeCborHead(3, strlen($text)) . $text;
    }

    /**
     * @param list<string> $encodedItems
     */
    public static function encodeCborArray(array $encodedItems): string
    {
        return self::encodeCborHead(4, count($encodedItems)) . implode('', $encodedItems);
    }

    /**
     * @param list<array{0: string, 1: string}> $encodedPairs
     */
    public static function encodeCborMap(array $encodedPairs): string
    {
        $body = '';
        foreach ($encodedPairs as [$key, $value]) {
            $body .= $key . $value;
        }
        return self::encodeCborHead(5, count($encodedPairs)) . $body;
    }

    public static function encodeCborHead(int $majorType, int $value): string
    {
        if ($value < 24) {
            return chr(($majorType << 5) | $value);
        }
        if ($value <= 0xFF) {
            return chr(($majorType << 5) | 24) . chr($value);
        }
        if ($value <= 0xFFFF) {
            return chr(($majorType << 5) | 25) . pack('n', $value);
        }
        if ($value <= 0xFFFFFFFF) {
            return chr(($majorType << 5) | 26) . pack('N', $value);
        }
        $bytes = '';
        for ($shift = 56; $shift >= 0; $shift -= 8) {
            $bytes .= chr(($value >> $shift) & 0xFF);
        }
        return chr(($majorType << 5) | 27) . $bytes;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function clientDataJson(
        string $type,
        string $challenge,
        array $overrides = [],
        ?bool $crossOrigin = false,
    ): string {
        $data = [
            'type' => $type,
            'challenge' => $challenge,
            'origin' => self::ORIGIN,
        ];
        if ($crossOrigin !== null) {
            $data['crossOrigin'] = $crossOrigin;
        }
        $data = array_merge($data, $overrides);
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    public static function attestationObject(
        string $authData,
        string $format = 'none',
        string $encodedStatement = "\xA0",
    ): string {
        return self::encodeCborMap([
            [self::encodeCborText('fmt'), self::encodeCborText($format)],
            [self::encodeCborText('attStmt'), $encodedStatement],
            [self::encodeCborText('authData'), self::encodeCborBytes($authData)],
        ]);
    }

    public static function registrationAuthenticatorData(
        string $credentialId,
        string $coseKeyBytes,
        int $signCount = 0,
        int $additionalFlags = 0,
        ?string $encodedExtensions = null,
        ?string $rpId = null,
    ): string {
        $flags = 0x01 | 0x40 | $additionalFlags;
        if ($encodedExtensions !== null) {
            $flags |= 0x80;
        }
        $authData = hash('sha256', $rpId ?? self::RP_ID, true)
            . chr($flags)
            . pack('N', $signCount)
            . hex2bin(self::AAGUID)
            . pack('n', strlen($credentialId))
            . $credentialId
            . $coseKeyBytes;
        if ($encodedExtensions !== null) {
            $authData .= $encodedExtensions;
        }
        return $authData;
    }

    public static function assertionAuthenticatorData(
        int $signCount = 0,
        int $flags = 0x01,
        ?string $encodedExtensions = null,
        ?string $rpId = null,
    ): string {
        if ($encodedExtensions !== null) {
            $flags |= 0x80;
        }
        $authData = hash('sha256', $rpId ?? self::RP_ID, true)
            . chr($flags)
            . pack('N', $signCount);
        if ($encodedExtensions !== null) {
            $authData .= $encodedExtensions;
        }
        return $authData;
    }

    public static function registrationResponse(
        string $challenge,
        string $algorithm = 'ES256',
        string $credentialId = self::CREDENTIAL_ID,
        ?array $transports = null,
        int $signCount = 0,
        ?string $clientDataJson = null,
        ?string $authData = null,
        ?string $attestationObject = null,
    ): RegistrationResponse {
        $authData ??= self::registrationAuthenticatorData(
            $credentialId,
            self::coseKeyBytes($algorithm),
            $signCount,
        );
        $clientDataJson ??= self::clientDataJson(
            'webauthn.create',
            $challenge,
            ['origin' => self::ORIGIN],
        );
        $attestationObject ??= self::attestationObject($authData);
        return new RegistrationResponse(
            Base64Url::encode($credentialId),
            Base64Url::encode($clientDataJson),
            Base64Url::encode($attestationObject),
            $transports,
        );
    }

    public static function assertionResponse(
        string $challenge,
        string $algorithm,
        string $authData,
        string $clientDataJson,
        string $credentialId = self::CREDENTIAL_ID,
        ?string $signature = null,
    ): AssertionResponse {
        $signedData = $authData . hash('sha256', $clientDataJson, true);
        $signature ??= self::sign($signedData, $algorithm);
        return new AssertionResponse(
            Base64Url::encode($credentialId),
            Base64Url::encode($clientDataJson),
            Base64Url::encode($authData),
            Base64Url::encode($signature),
        );
    }

    public static function sign(string $data, string $algorithm): string
    {
        $signature = '';
        $signed = openssl_sign($data, $signature, self::privateKey($algorithm), OPENSSL_ALGO_SHA256);
        if (!$signed) {
            throw new RuntimeException('Could not sign test data.');
        }
        return $signature;
    }
}

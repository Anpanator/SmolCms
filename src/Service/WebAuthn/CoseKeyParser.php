<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/**
 * Parses COSE EC2/P-256 (ES256) and RSA (RS256) public keys into canonical
 * SPKI DER base64url representations. Unsupported algorithms, curves, key
 * sizes, and malformed parameter maps are rejected.
 */
final readonly class CoseKeyParser
{
    private const array EC2_LABELS = [1, 3, -1, -2, -3];
    private const array RSA_LABELS = [1, 3, -1, -2];

    public function __construct(
        private CborDecoder $cborDecoder = new CborDecoder(),
        private SpkiKeyLoader $spkiKeyLoader = new SpkiKeyLoader(),
    ) {
    }

    public function parse(#[SensitiveParameter] string $coseKeyBytes): WebAuthnPublicKey
    {
        return $this->cborDecoder->decodeMap($coseKeyBytes)
            |> $this->parseMap(...);
    }

    public function parseMap(#[SensitiveParameter] CborValue $map): WebAuthnPublicKey
    {
        $entries = $this->extractIntegerEntries($map);
        $keyTypeValue = $entries[1] ?? null;
        if (!$keyTypeValue instanceof CborValue || !$keyTypeValue->isInteger()) {
            throw new WebAuthnException('Missing or invalid COSE key type.');
        }
        return match ($keyTypeValue->intValue()) {
            2 => $this->parseEc2($entries),
            3 => $this->parseRsa($entries),
            default => throw new WebAuthnException('Unsupported COSE key type.'),
        };
    }

    /**
     * @return array<int, CborValue>
     */
    private function extractIntegerEntries(#[SensitiveParameter] CborValue $map): array
    {
        if (!$map->isMap()) {
            throw new WebAuthnException('COSE key must be a CBOR map.');
        }
        $entries = [];
        foreach ($map->mapEntries() as $entry) {
            if (!$entry->key->isInteger()) {
                throw new WebAuthnException('COSE key labels must be integers.');
            }
            $label = $entry->key->intValue();
            if (array_key_exists($label, $entries)) {
                throw new WebAuthnException('Duplicate COSE key parameter.');
            }
            $entries[$label] = $entry->value;
        }
        return $entries;
    }

    /**
     * @param array<int, CborValue> $entries
     */
    private function parseEc2(#[SensitiveParameter] array $entries): WebAuthnPublicKey
    {
        $this->assertAllowedLabels($entries, self::EC2_LABELS);
        $algorithm = $this->requireAlgorithm($entries);
        if ($algorithm !== WebAuthnAlgorithm::ES256) {
            throw new WebAuthnException('COSE key algorithm does not match key type.');
        }
        if ($this->requireInt($entries, -1) !== 1) {
            throw new WebAuthnException('Unsupported COSE elliptic curve.');
        }
        $x = $this->requireBytes($entries, -2);
        $y = $this->requireBytes($entries, -3);
        if (strlen($x) !== 32 || strlen($y) !== 32) {
            throw new WebAuthnException('Invalid P-256 coordinate length.');
        }

        $algorithmIdentifier = $this->encodeDerSequence(
            hex2bin('06072a8648ce3d0201'),
            hex2bin('06082a8648ce3d030107'),
        );
        $publicKeyBits = $this->encodeDerBitString("\x04" . $x . $y);
        $der = $this->encodeDerSequence($algorithmIdentifier, $publicKeyBits);
        $this->spkiKeyLoader->loadDer($der, WebAuthnAlgorithm::ES256);
        $spkiBase64Url = $der |> Base64Url::encode(...);
        return new WebAuthnPublicKey(WebAuthnAlgorithm::ES256, $spkiBase64Url);
    }

    /**
     * @param array<int, CborValue> $entries
     */
    private function parseRsa(#[SensitiveParameter] array $entries): WebAuthnPublicKey
    {
        $this->assertAllowedLabels($entries, self::RSA_LABELS);
        $algorithm = $this->requireAlgorithm($entries);
        if ($algorithm !== WebAuthnAlgorithm::RS256) {
            throw new WebAuthnException('COSE key algorithm does not match key type.');
        }

        $modulus = $this->requireBytes($entries, -1) |> ltrim(?, "\x00");
        if ($modulus === '') {
            throw new WebAuthnException('Invalid RSA modulus.');
        }
        $modulusLastByte = ord($modulus[strlen($modulus) - 1]);
        if (($modulusLastByte & 1) === 0) {
            throw new WebAuthnException('Invalid RSA modulus.');
        }
        $modulusFirstByte = ord($modulus[0]);
        $modulusBits = (strlen($modulus) - 1) * 8 + self::byteBitLength($modulusFirstByte);
        if ($modulusBits < WebAuthnLimits::MIN_RSA_KEY_BITS
            || $modulusBits > WebAuthnLimits::MAX_RSA_KEY_BITS) {
            throw new WebAuthnException('Unsupported RSA key size.');
        }

        $exponent = $this->requireBytes($entries, -2) |> ltrim(?, "\x00");
        $exponentValue = self::unsignedBytesToInt($exponent);
        if ($exponentValue < 3 || ($exponentValue & 1) === 0 || $exponentValue > 0x7FFFFFFF) {
            throw new WebAuthnException('Invalid RSA public exponent.');
        }

        $algorithmIdentifier = $this->encodeDerSequence(
            "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01",
            "\x05\x00",
        );
        $modulusInteger = $this->encodeDerInteger($modulus);
        $exponentInteger = $this->encodeDerInteger($exponent);
        $rsaPublicKey = $this->encodeDerSequence($modulusInteger, $exponentInteger);
        $publicKeyBits = $this->encodeDerBitString($rsaPublicKey);
        $der = $this->encodeDerSequence($algorithmIdentifier, $publicKeyBits);
        $this->spkiKeyLoader->loadDer($der, WebAuthnAlgorithm::RS256);
        $spkiBase64Url = $der |> Base64Url::encode(...);
        return new WebAuthnPublicKey(WebAuthnAlgorithm::RS256, $spkiBase64Url);
    }

    /**
     * @param array<int, CborValue> $entries
     * @param list<int> $allowedLabels
     */
    private function assertAllowedLabels(
        #[SensitiveParameter] array $entries,
        array $allowedLabels,
    ): void {
        if (count($entries) !== count($allowedLabels)) {
            throw new WebAuthnException('Incomplete or unexpected COSE key parameters.');
        }
        foreach (array_keys($entries) as $label) {
            if (!in_array($label, $allowedLabels, true)) {
                throw new WebAuthnException('Unsupported COSE key parameter.');
            }
        }
    }

    /**
     * @param array<int, CborValue> $entries
     */
    private function requireInt(#[SensitiveParameter] array $entries, int $label): int
    {
        $value = $entries[$label] ?? null;
        if (!$value instanceof CborValue || !$value->isInteger()) {
            throw new WebAuthnException('Invalid COSE key parameter type.');
        }
        return $value->intValue();
    }

    /**
     * @param array<int, CborValue> $entries
     */
    private function requireBytes(#[SensitiveParameter] array $entries, int $label): string
    {
        $value = $entries[$label] ?? null;
        if (!$value instanceof CborValue || !$value->isByteString()) {
            throw new WebAuthnException('Invalid COSE key parameter type.');
        }
        return $value->stringValue();
    }

    /**
     * @param array<int, CborValue> $entries
     */
    private function requireAlgorithm(#[SensitiveParameter] array $entries): WebAuthnAlgorithm
    {
        $algorithm = $this->requireInt($entries, 3) |> WebAuthnAlgorithm::tryFrom(...);
        return $algorithm ?? throw new WebAuthnException('Unsupported COSE key algorithm.');
    }

    private function encodeDerSequence(#[SensitiveParameter] string ...$items): string
    {
        $content = implode('', $items);
        return "\x30" . $this->encodeDerLength(strlen($content)) . $content;
    }

    private function encodeDerBitString(#[SensitiveParameter] string $content): string
    {
        return "\x03" . $this->encodeDerLength(strlen($content) + 1) . "\x00" . $content;
    }

    private function encodeDerInteger(#[SensitiveParameter] string $unsignedBigEndian): string
    {
        $value = $unsignedBigEndian |> ltrim(?, "\x00");
        if ($value === '') {
            throw new WebAuthnException('Invalid DER integer value.');
        }
        if ((ord($value[0]) & 0x80) !== 0) {
            $value = "\x00" . $value;
        }
        return "\x02" . $this->encodeDerLength(strlen($value)) . $value;
    }

    private function encodeDerLength(int $length): string
    {
        if ($length < 0) {
            throw new WebAuthnException('Invalid DER length.');
        }
        if ($length < 0x80) {
            return chr($length);
        }

        $bytes = '';
        while ($length > 0) {
            $bytes = chr($length & 0xFF) . $bytes;
            $length >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function byteBitLength(int $byte): int
    {
        $bits = 0;
        while ($byte > 0) {
            $bits++;
            $byte >>= 1;
        }
        return $bits;
    }

    private static function unsignedBytesToInt(#[SensitiveParameter] string $bytes): int
    {
        if ($bytes === '') {
            return 0;
        }
        if (strlen($bytes) > 4) {
            throw new WebAuthnException('Invalid RSA public exponent.');
        }
        $value = 0;
        foreach (str_split($bytes) as $byte) {
            $value = ($value << 8) | ord($byte);
        }
        return $value;
    }
}

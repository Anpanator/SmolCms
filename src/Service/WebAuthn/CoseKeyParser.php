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
        return $this->fromMap($this->cborDecoder->decodeMap($coseKeyBytes));
    }

    /**
     * @param array<array-key, mixed> $map
     */
    public function fromMap(#[SensitiveParameter] array $map): WebAuthnPublicKey
    {
        $keyType = $map[1] ?? null;
        if (!is_int($keyType)) {
            throw new WebAuthnException('Missing or invalid COSE key type.');
        }
        return match ($keyType) {
            2 => $this->parseEc2($map),
            3 => $this->parseRsa($map),
            default => throw new WebAuthnException('Unsupported COSE key type.'),
        };
    }

    /**
     * @param array<array-key, mixed> $map
     */
    private function parseEc2(array $map): WebAuthnPublicKey
    {
        $this->assertAllowedLabels($map, self::EC2_LABELS);
        $algorithm = $this->requireAlgorithm($map);
        if ($algorithm !== WebAuthnAlgorithm::ES256) {
            throw new WebAuthnException('COSE key algorithm does not match key type.');
        }
        if ($this->requireInt($map, -1) !== 1) {
            throw new WebAuthnException('Unsupported COSE elliptic curve.');
        }
        $x = $this->requireBytes($map, -2);
        $y = $this->requireBytes($map, -3);
        if (strlen($x) !== 32 || strlen($y) !== 32) {
            throw new WebAuthnException('Invalid P-256 coordinate length.');
        }

        $der = $this->encodeDerSequence(
            $this->encodeDerSequence(
                hex2bin('06072a8648ce3d0201'),
                hex2bin('06082a8648ce3d030107'),
            ),
            $this->encodeDerBitString("\x04" . $x . $y),
        );
        $this->spkiKeyLoader->loadDer($der, WebAuthnAlgorithm::ES256);
        return new WebAuthnPublicKey(WebAuthnAlgorithm::ES256, Base64Url::encode($der));
    }

    /**
     * @param array<array-key, mixed> $map
     */
    private function parseRsa(array $map): WebAuthnPublicKey
    {
        $this->assertAllowedLabels($map, self::RSA_LABELS);
        $algorithm = $this->requireAlgorithm($map);
        if ($algorithm !== WebAuthnAlgorithm::RS256) {
            throw new WebAuthnException('COSE key algorithm does not match key type.');
        }

        $modulus = ltrim($this->requireBytes($map, -1), "\x00");
        if ($modulus === '' || (ord($modulus[strlen($modulus) - 1]) & 1) === 0) {
            throw new WebAuthnException('Invalid RSA modulus.');
        }
        $modulusBits = (strlen($modulus) - 1) * 8 + self::byteBitLength(ord($modulus[0]));
        if ($modulusBits < WebAuthnLimits::MIN_RSA_KEY_BITS
            || $modulusBits > WebAuthnLimits::MAX_RSA_KEY_BITS) {
            throw new WebAuthnException('Unsupported RSA key size.');
        }

        $exponent = ltrim($this->requireBytes($map, -2), "\x00");
        $exponentValue = self::unsignedBytesToInt($exponent);
        if ($exponentValue < 3 || ($exponentValue & 1) === 0 || $exponentValue > 0x7FFFFFFF) {
            throw new WebAuthnException('Invalid RSA public exponent.');
        }

        $der = $this->encodeDerSequence(
            $this->encodeDerSequence(
                "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01",
                "\x05\x00",
            ),
            $this->encodeDerBitString(
                $this->encodeDerSequence(
                    $this->encodeDerInteger($modulus),
                    $this->encodeDerInteger($exponent),
                ),
            ),
        );
        $this->spkiKeyLoader->loadDer($der, WebAuthnAlgorithm::RS256);
        return new WebAuthnPublicKey(WebAuthnAlgorithm::RS256, Base64Url::encode($der));
    }

    /**
     * @param array<array-key, mixed> $map
     * @param list<int> $allowedLabels
     */
    private function assertAllowedLabels(array $map, array $allowedLabels): void
    {
        if (count($map) !== count($allowedLabels)) {
            throw new WebAuthnException('Incomplete or unexpected COSE key parameters.');
        }
        foreach (array_keys($map) as $label) {
            if (!is_int($label) || !in_array($label, $allowedLabels, true)) {
                throw new WebAuthnException('Unsupported COSE key parameter.');
            }
        }
    }

    /**
     * @param array<array-key, mixed> $map
     */
    private function requireInt(array $map, int $label): int
    {
        $value = $map[$label] ?? null;
        if (!is_int($value)) {
            throw new WebAuthnException('Invalid COSE key parameter type.');
        }
        return $value;
    }

    /**
     * @param array<array-key, mixed> $map
     */
    private function requireBytes(array $map, int $label): string
    {
        $value = $map[$label] ?? null;
        if (!is_string($value)) {
            throw new WebAuthnException('Invalid COSE key parameter type.');
        }
        return $value;
    }

    /**
     * @param array<array-key, mixed> $map
     */
    private function requireAlgorithm(array $map): WebAuthnAlgorithm
    {
        return WebAuthnAlgorithm::tryFrom($this->requireInt($map, 3))
            ?? throw new WebAuthnException('Unsupported COSE key algorithm.');
    }

    private function encodeDerSequence(string ...$items): string
    {
        $content = implode('', $items);
        return "\x30" . $this->encodeDerLength(strlen($content)) . $content;
    }

    private function encodeDerBitString(string $content): string
    {
        return "\x03" . $this->encodeDerLength(strlen($content) + 1) . "\x00" . $content;
    }

    private function encodeDerInteger(string $unsignedBigEndian): string
    {
        $value = ltrim($unsignedBigEndian, "\x00");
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

    private static function unsignedBytesToInt(string $bytes): int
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

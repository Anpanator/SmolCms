<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/**
 * Strict unpadded base64url encoding and decoding. Decoding accepts only the
 * URL-safe alphabet, valid lengths, and canonical trailing bits.
 */
final class Base64Url
{
    private function __construct()
    {
    }

    public static function encode(#[SensitiveParameter] string $data): string
    {
        return base64_encode($data)
            |> strtr(?, '+/', '-_')
            |> rtrim(?, '=');
    }

    public static function decode(#[SensitiveParameter] string $encoded): string
    {
        $length = strlen($encoded);
        if ($length % 4 === 1) {
            throw new WebAuthnException('Invalid base64url length.');
        }
        if ($length > 0 && preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded) !== 1) {
            throw new WebAuthnException('Invalid base64url characters.');
        }
        if ($length === 0) {
            return '';
        }

        $decoded = base64_decode(
            strtr($encoded, '-_', '+/') . str_repeat('=', (4 - $length % 4) % 4),
            true,
        );
        if ($decoded === false) {
            throw new WebAuthnException('Invalid base64url encoding.');
        }
        if (self::encode($decoded) !== $encoded) {
            throw new WebAuthnException('Non-canonical base64url encoding.');
        }
        return $decoded;
    }

    public static function maxEncodedLength(int $decodedBytes): int
    {
        return intdiv($decodedBytes * 4 + 2, 3);
    }
}

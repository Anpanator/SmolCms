<?php

declare(strict_types=1);

namespace SmolCms\Service\ShareLink;

use InvalidArgumentException;
use SensitiveParameter;
use SmolCms\Data\Constant\ShareLinkLimits;

/**
 * Deterministic share-link canonicalization, HMAC signing, and token parsing.
 *
 * A token is the public lookup id plus the HMAC-SHA256 signature over the page
 * key and canonicalized page parameters. Secrets are stored as lowercase hex
 * but used as raw bytes for HMAC.
 */
readonly class ShareLinkSignatureService
{
    public function generatePublicId(): string
    {
        return bin2hex(random_bytes(ShareLinkLimits::PUBLIC_ID_BYTES));
    }

    public function generateSecret(): string
    {
        return bin2hex(random_bytes(ShareLinkLimits::SECRET_BYTES));
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    public function canonicalize(string $pageKey, array $parameters): string
    {
        if ($pageKey === '' || !mb_check_encoding($pageKey, 'UTF-8')) {
            throw new InvalidArgumentException('Share link page key must be a non-empty UTF-8 string.');
        }
        if (count($parameters) > ShareLinkLimits::MAX_PARAMETERS) {
            throw new InvalidArgumentException('Share link parameters exceed the maximum entry count.');
        }

        foreach ($parameters as $key => $value) {
            if (!is_string($key) || $key === '' || !is_string($value) || $value === '') {
                throw new InvalidArgumentException(
                    'Share link parameters must map non-empty string keys to non-empty string values.',
                );
            }
            if (!mb_check_encoding($key, 'UTF-8') || !mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidArgumentException('Share link parameters must be valid UTF-8.');
            }
            if (mb_strlen($key, 'UTF-8') > ShareLinkLimits::MAX_PARAMETER_KEY_LENGTH
                || mb_strlen($value, 'UTF-8') > ShareLinkLimits::MAX_PARAMETER_VALUE_LENGTH) {
                throw new InvalidArgumentException('Share link parameter exceeds the maximum length.');
            }
        }

        ksort($parameters, SORT_STRING);
        $pairs = [];
        foreach ($parameters as $key => $value) {
            $pairs[] = rawurlencode($key) . '=' . rawurlencode($value);
        }

        return $pageKey . "\n" . implode('&', $pairs);
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    public function sign(
        string $pageKey,
        array $parameters,
        #[SensitiveParameter] string $secret,
    ): string {
        return hash_hmac(
            'sha256',
            $this->canonicalize($pageKey, $parameters),
            self::decodeSecret($secret),
        );
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    public function verify(
        string $pageKey,
        array $parameters,
        #[SensitiveParameter] string $secret,
        #[SensitiveParameter] string $signature,
    ): bool {
        if (!self::isValidSecret($secret) || !self::isValidSignature($signature)) {
            return false;
        }

        try {
            $expected = $this->sign($pageKey, $parameters, $secret);
        } catch (InvalidArgumentException) {
            return false;
        }

        return hash_equals($expected, $signature);
    }

    public function buildToken(string $publicId, #[SensitiveParameter] string $signature): string
    {
        return $publicId . '.' . $signature;
    }

    /**
     * @return array{publicId: string, signature: string}|null
     */
    public function parseToken(#[SensitiveParameter] string $token): ?array
    {
        $expectedLength = ShareLinkLimits::PUBLIC_ID_LENGTH + 1 + ShareLinkLimits::SIGNATURE_LENGTH;
        if (strlen($token) !== $expectedLength
            || preg_match(ShareLinkLimits::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }

        return [
            'publicId' => substr($token, 0, ShareLinkLimits::PUBLIC_ID_LENGTH),
            'signature' => substr($token, ShareLinkLimits::PUBLIC_ID_LENGTH + 1),
        ];
    }

    private static function isValidSecret(#[SensitiveParameter] string $secret): bool
    {
        return strlen($secret) === ShareLinkLimits::SECRET_LENGTH
            && preg_match('/^[0-9a-f]{' . ShareLinkLimits::SECRET_LENGTH . '}$/', $secret) === 1;
    }

    private static function isValidSignature(#[SensitiveParameter] string $signature): bool
    {
        return strlen($signature) === ShareLinkLimits::SIGNATURE_LENGTH
            && preg_match('/^[0-9a-f]{' . ShareLinkLimits::SIGNATURE_LENGTH . '}$/', $signature) === 1;
    }

    private static function decodeSecret(#[SensitiveParameter] string $secret): string
    {
        if (!self::isValidSecret($secret)) {
            throw new InvalidArgumentException(
                'Share link secret must be ' . ShareLinkLimits::SECRET_LENGTH . ' lowercase hex characters.',
            );
        }
        $decoded = hex2bin($secret);
        if ($decoded === false) {
            throw new InvalidArgumentException('Share link secret could not be decoded.');
        }

        return $decoded;
    }
}

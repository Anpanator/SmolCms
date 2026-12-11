<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

/**
 * Resolves the client address used by rate limits and audit contexts.
 *
 * REMOTE_ADDR is authoritative unless it matches TRUSTED_PROXIES. Only then is
 * X-Forwarded-For consulted, using its right-most entry: that value is appended
 * by the nearest trusted proxy, while left-most entries are client-controlled.
 * A missing, malformed, or empty forwarded value falls back to REMOTE_ADDR so a
 * proxy misconfiguration cannot invent an address.
 *
 * Trusted proxy entries are IP addresses or CIDR ranges; IPv4 and IPv6 are
 * supported, and array entries may themselves contain comma-separated values.
 * Invalid entries are ignored rather than broadening trust.
 */
final readonly class ClientAddressResolver
{
    /** @var list<array{address: string, prefixLength: int}> */
    private array $trustedProxies;

    /**
     * @param array<array-key, mixed>|string|null $trustedProxies
     */
    public function __construct(array|string|null $trustedProxies = [])
    {
        $this->trustedProxies = self::parseTrustedProxies($trustedProxies);
    }

    /**
     * Returns the address rate limits and audit contexts should use.
     */
    public function resolve(?string $remoteAddress, ?string $forwardedFor): ?string
    {
        if ($remoteAddress === null || $remoteAddress === '') {
            return null;
        }

        if (!$this->isTrustedProxy($remoteAddress)) {
            return $remoteAddress;
        }

        return self::rightmostForwardedAddress($forwardedFor) ?? $remoteAddress;
    }

    private function isTrustedProxy(string $address): bool
    {
        $packedAddress = self::packValidIp($address);
        if ($packedAddress === null) {
            return false;
        }

        foreach ($this->trustedProxies as $trustedProxy) {
            if (self::matches($packedAddress, $trustedProxy)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{address: string, prefixLength: int} $trustedProxy
     */
    private static function matches(string $packedAddress, array $trustedProxy): bool
    {
        if (strlen($packedAddress) !== strlen($trustedProxy['address'])) {
            return false;
        }

        $prefixLength = $trustedProxy['prefixLength'];
        $fullBytes = intdiv($prefixLength, 8);
        if (strncmp($packedAddress, $trustedProxy['address'], $fullBytes) !== 0) {
            return false;
        }

        $remainingBits = $prefixLength % 8;
        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
        return (ord($packedAddress[$fullBytes]) & $mask)
            === (ord($trustedProxy['address'][$fullBytes]) & $mask);
    }

    /**
     * @param array<array-key, mixed>|string|null $configured
     * @return list<array{address: string, prefixLength: int}>
     */
    private static function parseTrustedProxies(array|string|null $configured): array
    {
        $configuredEntries = match (true) {
            is_string($configured) => [$configured],
            is_array($configured) => $configured,
            default => [],
        };

        $trustedProxies = [];
        foreach ($configuredEntries as $configuredEntry) {
            if (!is_string($configuredEntry)) {
                continue;
            }
            foreach (explode(',', $configuredEntry) as $entry) {
                $trustedProxy = self::parseTrustedProxy(trim($entry));
                if ($trustedProxy !== null) {
                    $trustedProxies[] = $trustedProxy;
                }
            }
        }

        return $trustedProxies;
    }

    /**
     * @return array{address: string, prefixLength: int}|null
     */
    private static function parseTrustedProxy(string $entry): ?array
    {
        if ($entry === '') {
            return null;
        }

        $parts = explode('/', $entry);
        if (count($parts) > 2) {
            return null;
        }

        $packedAddress = self::packValidIp($parts[0]);
        if ($packedAddress === null) {
            return null;
        }

        $maxPrefixLength = strlen($packedAddress) === 4 ? 32 : 128;
        if (count($parts) === 1) {
            return ['address' => $packedAddress, 'prefixLength' => $maxPrefixLength];
        }

        $prefix = $parts[1];
        if ($prefix === '' || !ctype_digit($prefix)) {
            return null;
        }

        $prefixLength = (int)$prefix;
        if ($prefixLength > $maxPrefixLength) {
            return null;
        }

        return ['address' => $packedAddress, 'prefixLength' => $prefixLength];
    }

    private static function packValidIp(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packedAddress = inet_pton($address);
        return $packedAddress === false ? null : $packedAddress;
    }

    private static function rightmostForwardedAddress(?string $forwardedFor): ?string
    {
        if ($forwardedFor === null) {
            return null;
        }

        $entries = explode(',', $forwardedFor);
        $candidate = trim($entries[array_key_last($entries)]);
        return filter_var($candidate, FILTER_VALIDATE_IP) === false ? null : $candidate;
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

/**
 * Matches peer addresses against the configured trusted reverse proxies.
 *
 * Trusted proxy entries are IP addresses or CIDR ranges; IPv4 and IPv6 are
 * supported, and array entries may themselves contain comma-separated values.
 * Invalid entries are ignored rather than broadening trust. Both
 * ClientAddressResolver and RequestSchemeResolver use this matcher, so
 * X-Forwarded-For and X-Forwarded-Proto share one trust boundary.
 */
final readonly class TrustedProxyMatcher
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
     * Returns whether a peer address belongs to a configured proxy network.
     * A missing address or an address that is not a valid IP is never trusted.
     */
    public function isTrusted(?string $address): bool
    {
        if ($address === null || $address === '') {
            return false;
        }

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
}

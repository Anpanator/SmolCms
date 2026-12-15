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
 * Trusted proxy parsing and CIDR matching live in TrustedProxyMatcher, which
 * RequestSchemeResolver shares.
 */
final readonly class ClientAddressResolver
{
    private TrustedProxyMatcher $trustedProxyMatcher;

    /**
     * @param array<array-key, mixed>|string|TrustedProxyMatcher|null $trustedProxies
     */
    public function __construct(array|string|TrustedProxyMatcher|null $trustedProxies = [])
    {
        $this->trustedProxyMatcher = $trustedProxies instanceof TrustedProxyMatcher
            ? $trustedProxies
            : new TrustedProxyMatcher($trustedProxies);
    }

    /**
     * Returns the address rate limits and audit contexts should use.
     */
    public function resolve(?string $remoteAddress, ?string $forwardedFor): ?string
    {
        if ($remoteAddress === null || $remoteAddress === '') {
            return null;
        }

        if (!$this->trustedProxyMatcher->isTrusted($remoteAddress)) {
            return $remoteAddress;
        }

        return self::rightmostForwardedAddress($forwardedFor) ?? $remoteAddress;
    }

    private static function rightmostForwardedAddress(?string $forwardedFor): ?string
    {
        if ($forwardedFor === null) {
            return null;
        }

        $entries = explode(',', $forwardedFor);
        $candidate = $entries[array_key_last($entries)] |> trim(...);
        return filter_var($candidate, FILTER_VALIDATE_IP) === false ? null : $candidate;
    }
}

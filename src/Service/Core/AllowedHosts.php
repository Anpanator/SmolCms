<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use InvalidArgumentException;
use ValueError;

/**
 * Parsed and validated Host-header allowlist.
 *
 * The configured list defaults to the loopback names used by local
 * development. A deployment must add its public hostnames in config.local.php.
 * An empty or invalid list is rejected while the service graph is built, so a
 * deployment cannot silently accept arbitrary Host headers. Entries are
 * hostnames or IP addresses, optionally with a port; a bare entry matches any
 * port, and IPv6 literals are bracketed (`[::1]`).
 */
final readonly class AllowedHosts
{
    /** @var list<array{host: string, port: int, explicitPort: bool}> */
    private array $entries;

    /**
     * @param array<array-key, mixed>|string|null $configured
     * @throws InvalidArgumentException when the list is empty or an entry is invalid.
     */
    public function __construct(array|string|null $configured)
    {
        $entries = self::parseConfigured($configured);
        if ($entries === []) {
            throw new InvalidArgumentException(
                'ALLOWED_HOSTS must contain at least one hostname or IP address. Set the deployment\'s '
                . 'public hostnames in config.local.php; local development defaults to localhost and 127.0.0.1.',
            );
        }
        $this->entries = $entries;
    }

    /**
     * @param array{host: string, port: int, explicitPort: bool} $requestHost
     *        A value returned by parseHostValue().
     */
    public function allows(array $requestHost): bool
    {
        foreach ($this->entries as $allowedHost) {
            if ($allowedHost['host'] !== $requestHost['host']) {
                continue;
            }
            if ($allowedHost['explicitPort'] && $allowedHost['port'] !== $requestHost['port']) {
                continue;
            }
            return true;
        }

        return false;
    }

    /**
     * Parses a hostname or IP address with an optional port. The result is
     * null for a malformed value. Callers use the same parser for configured
     * entries and the request's Host header.
     *
     * @return array{host: string, port: int, explicitPort: bool}|null
     */
    public static function parseHostValue(string $value, bool $isHttps): ?array
    {
        $value = trim($value);
        if ($value === '' || preg_match('/[\s\/\\\\@?#]/', $value) === 1) {
            return null;
        }

        try {
            $parts = parse_url(($isHttps ? 'https' : 'http') . '://' . $value);
        } catch (ValueError) {
            return null;
        }
        if ($parts === false
            || !isset($parts['host'])
            || $parts['host'] === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['path'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        $hostForValidation = $host;
        if (str_starts_with($hostForValidation, '[') && str_ends_with($hostForValidation, ']')) {
            $hostForValidation = substr($hostForValidation, 1, -1);
        }
        $isValidHost = filter_var($hostForValidation, FILTER_VALIDATE_IP) !== false
            || filter_var($hostForValidation, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
        if (!$isValidHost) {
            return null;
        }

        $explicitPort = $parts['port'] ?? null;
        if ($explicitPort !== null && ($explicitPort < 1 || $explicitPort > 65535)) {
            return null;
        }
        return [
            'host' => $host,
            'port' => $explicitPort ?? ($isHttps ? 443 : 80),
            'explicitPort' => $explicitPort !== null,
        ];
    }

    /**
     * @param array<array-key, mixed>|string|null $configured
     * @return list<array{host: string, port: int, explicitPort: bool}>
     */
    private static function parseConfigured(array|string|null $configured): array
    {
        $configuredEntries = match (true) {
            is_string($configured) => [$configured],
            is_array($configured) => $configured,
            default => [],
        };

        $entries = [];
        foreach ($configuredEntries as $configuredEntry) {
            if (!is_string($configuredEntry)) {
                throw new InvalidArgumentException(
                    'ALLOWED_HOSTS entries must be strings; found ' . get_debug_type($configuredEntry) . '.',
                );
            }
            foreach (explode(',', $configuredEntry) as $entry) {
                $entry = trim($entry);
                $parsedEntry = self::parseHostValue($entry, isHttps: false);
                if ($parsedEntry === null) {
                    throw new InvalidArgumentException(
                        "ALLOWED_HOSTS contains an invalid hostname or IP address: '$entry'.",
                    );
                }
                $entries[] = $parsedEntry;
            }
        }

        return $entries;
    }
}

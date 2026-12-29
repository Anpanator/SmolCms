<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use Closure;
use InvalidArgumentException;

/**
 * Resolves the deployed commit hash from SMOLCMS_COMMIT_HASH.
 *
 * The environment source is injectable so tests do not change process
 * environment state. An unset or blank value disables client version
 * enforcement for local development, tests, and plain Compose setups.
 */
final class DeployedCommitHash
{
    public const string ENVIRONMENT_VARIABLE = 'SMOLCMS_COMMIT_HASH';
    public const string HASH_PATTERN = '/^[0-9a-f]{7,40}$/D';

    private ?string $hash = null;
    private bool $resolved = false;

    public function __construct(
        private string|Closure|null $source = null,
    )
    {
    }

    public function getHash(): ?string
    {
        if (!$this->resolved) {
            $this->hash = $this->resolveHash();
            $this->resolved = true;
        }

        return $this->hash;
    }

    public function isEnabled(): bool
    {
        return $this->getHash() !== null;
    }

    private function resolveHash(): ?string
    {
        $rawHash = match (true) {
            $this->source instanceof Closure => ($this->source)(self::ENVIRONMENT_VARIABLE),
            is_string($this->source) => $this->source,
            default => getenv(self::ENVIRONMENT_VARIABLE),
        };
        if (!is_string($rawHash)) {
            return null;
        }

        $hash = trim($rawHash);
        if ($hash === '') {
            return null;
        }
        if (preg_match(self::HASH_PATTERN, $hash) !== 1) {
            throw new InvalidArgumentException(
                self::ENVIRONMENT_VARIABLE
                . ' must contain a lowercase hexadecimal commit hash of 7 to 40 characters.',
            );
        }

        return $hash;
    }
}

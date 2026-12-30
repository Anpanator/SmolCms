<?php

declare(strict_types=1);

namespace SmolCms\Data\DTO;

use InvalidArgumentException;

/** Outcome of a step-up re-authentication attempt. */
final readonly class ReauthenticationResult
{
    private function __construct(
        public bool $succeeded,
        public ?int $retryAfterSeconds,
    ) {
    }

    public static function success(): self
    {
        return new self(true, null);
    }

    public static function invalid(): self
    {
        return new self(false, null);
    }

    public static function rateLimited(int $retryAfterSeconds): self
    {
        if ($retryAfterSeconds < 1) {
            throw new InvalidArgumentException('Retry-After delay must be a positive integer.');
        }
        return new self(false, $retryAfterSeconds);
    }

    public function isRateLimited(): bool
    {
        return $this->retryAfterSeconds !== null;
    }
}

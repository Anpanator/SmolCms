<?php

declare(strict_types=1);

namespace SmolCms\Data\DTO;

use InvalidArgumentException;

/** Outcome of completing the WebAuthn second-factor login step. */
final readonly class WebAuthnLoginResult
{
    private function __construct(
        public bool $succeeded,
        public ?SessionUserData $user,
        public ?string $theme,
        public ?int $retryAfterSeconds,
    ) {
    }

    public static function success(SessionUserData $user, string $theme): self
    {
        return new self(true, $user, $theme, null);
    }

    public static function invalid(): self
    {
        return new self(false, null, null, null);
    }

    public static function rateLimited(int $retryAfterSeconds): self
    {
        if ($retryAfterSeconds < 1) {
            throw new InvalidArgumentException('Retry-After delay must be a positive integer.');
        }
        return new self(false, null, null, $retryAfterSeconds);
    }

    public function isRateLimited(): bool
    {
        return $this->retryAfterSeconds !== null;
    }
}

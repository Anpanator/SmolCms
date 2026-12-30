<?php

declare(strict_types=1);

namespace SmolCms\Data\DTO;

/** Pending second-factor login context; never an authenticated session. */
readonly class WebAuthnPendingLogin
{
    public function __construct(
        public int $userId,
        public string $loginName,
        public ?string $clientAddress,
        public int $expiresAt,
    ) {
    }
}

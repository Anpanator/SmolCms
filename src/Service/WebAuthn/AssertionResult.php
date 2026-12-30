<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

/** Verified assertion result with the counter to persist. */
readonly class AssertionResult
{
    public function __construct(
        public int $newSignCount,
        public bool $userVerified,
    ) {
    }
}

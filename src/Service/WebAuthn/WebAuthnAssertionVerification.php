<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use DateTime;
use SmolCms\Data\Persistence\WebAuthnCredentialEntity;

/** Verified assertion result with the updated credential and counter. */
readonly class WebAuthnAssertionVerification
{
    public function __construct(
        public WebAuthnCredentialEntity $credential,
        public int $newSignCount,
        public bool $userVerified,
        public DateTime $lastUsedAt,
    ) {
    }
}

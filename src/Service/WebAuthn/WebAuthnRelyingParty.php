<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

/** Validated relying party ID and expected origin derived from the request URL. */
readonly class WebAuthnRelyingParty
{
    public function __construct(
        public string $rpId,
        public string $origin,
    ) {
    }
}

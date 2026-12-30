<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

/** Assertion response fields as sent by the browser, base64url encoded. */
readonly class AssertionResponse
{
    public function __construct(
        public string $credentialId,
        public string $clientDataJson,
        public string $authenticatorData,
        public string $signature,
    ) {
    }
}

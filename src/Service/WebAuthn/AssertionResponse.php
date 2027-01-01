<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/** Assertion response fields as sent by the browser, base64url encoded. */
readonly class AssertionResponse
{
    public function __construct(
        #[SensitiveParameter] public string $credentialId,
        #[SensitiveParameter] public string $clientDataJson,
        #[SensitiveParameter] public string $authenticatorData,
        #[SensitiveParameter] public string $signature,
    ) {
    }
}

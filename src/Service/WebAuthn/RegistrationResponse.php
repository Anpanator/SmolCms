<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/**
 * Registration response fields as sent by the browser, base64url encoded.
 *
 * @param list<string>|null $transports
 */
readonly class RegistrationResponse
{
    public function __construct(
        #[SensitiveParameter] public string $credentialId,
        #[SensitiveParameter] public string $clientDataJson,
        #[SensitiveParameter] public string $attestationObject,
        public ?array $transports = null,
    ) {
    }
}

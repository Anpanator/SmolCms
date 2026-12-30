<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

/**
 * Registration response fields as sent by the browser, base64url encoded.
 *
 * @param list<string>|null $transports
 */
readonly class RegistrationResponse
{
    public function __construct(
        public string $credentialId,
        public string $clientDataJson,
        public string $attestationObject,
        public ?array $transports = null,
    ) {
    }
}

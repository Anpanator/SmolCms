<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

/** Shared input bounds for WebAuthn parsing and verification. */
final class WebAuthnLimits
{
    public const int MAX_CLIENT_DATA_BYTES = 8192;
    public const int MAX_AUTHENTICATOR_DATA_BYTES = 16384;
    public const int MAX_ATTESTATION_OBJECT_BYTES = 131072;
    public const int MAX_SIGNATURE_BYTES = 1024;
    public const int MAX_CREDENTIAL_ID_BYTES = 1023;
    public const int MAX_USER_HANDLE_BYTES = 64;
    public const int MAX_CHALLENGE_BYTES = 128;
    public const int MAX_ORIGIN_BYTES = 1024;
    public const int MAX_RP_ID_BYTES = 253;
    public const int MAX_ATTESTATION_FORMAT_BYTES = 64;
    public const int MAX_TRANSPORTS = 6;
    public const int MAX_SPKI_BYTES = 1024;
    public const int MAX_CREDENTIAL_NAME_LENGTH = 100;
    public const array ALLOWED_TRANSPORTS = [
        'usb',
        'nfc',
        'ble',
        'smart-card',
        'hybrid',
        'internal',
    ];

    public const int CHALLENGE_BYTES = 32;
    public const int CEREMONY_STATE_TTL_SECONDS = 300;
    public const int CEREMONY_TIMEOUT_MS = 60000;

    public const int MAX_CBOR_BYTES = 131072;
    public const int MAX_CBOR_DEPTH = 16;
    public const int MAX_CBOR_ITEMS = 4096;

    public const int MIN_RSA_KEY_BITS = 2048;
    public const int MAX_RSA_KEY_BITS = 4096;

    private function __construct()
    {
    }
}

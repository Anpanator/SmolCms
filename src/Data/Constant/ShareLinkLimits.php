<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

/** Shared bounds and token formats for page-scoped share links. */
final class ShareLinkLimits
{
    public const int MAX_NAME_LENGTH = 100;
    public const int DEFAULT_VALIDITY_SECONDS = 86400;

    public const int PUBLIC_ID_BYTES = 16;
    public const int PUBLIC_ID_LENGTH = 32;
    public const int SECRET_BYTES = 32;
    public const int SECRET_LENGTH = 64;
    public const int SIGNATURE_LENGTH = 64;
    public const string TOKEN_PATTERN = '/^[0-9a-f]{32}\.[0-9a-f]{64}$/';

    public const int MAX_PARAMETERS = 10;
    public const int MAX_PARAMETER_KEY_LENGTH = 100;
    public const int MAX_PARAMETER_VALUE_LENGTH = 1000;

    private function __construct()
    {
    }
}

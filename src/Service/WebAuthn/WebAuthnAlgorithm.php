<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

/** COSE algorithm identifiers supported by the WebAuthn verifier. */
enum WebAuthnAlgorithm: int
{
    case ES256 = -7;
    case RS256 = -257;
}

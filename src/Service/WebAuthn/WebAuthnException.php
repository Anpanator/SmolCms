<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use InvalidArgumentException;

/**
 * A malformed, oversized, or unverifiable WebAuthn input. Messages identify
 * the failed check without echoing credentials, keys, or signatures.
 */
final class WebAuthnException extends InvalidArgumentException
{
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn\Exception;

use InvalidArgumentException;

/**
 * Malformed or invalid WebAuthn domain input, such as an invalid credential
 * name, host, protocol, or user handle. Messages contain no secrets.
 */
final class WebAuthnValidationException extends InvalidArgumentException
{
}

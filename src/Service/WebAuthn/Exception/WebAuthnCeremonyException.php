<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn\Exception;

use RuntimeException;
use Throwable;

/**
 * A missing, expired, replayed, wrong-owner, or cryptographically invalid
 * WebAuthn ceremony. Callers map this to registration 400 or assertion 401.
 * Messages contain no secrets or credential material.
 */
final class WebAuthnCeremonyException extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}

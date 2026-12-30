<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn\Exception;

use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Exception\HttpException;

/** A credential ID is already registered for another user or authenticator. */
final class WebAuthnDuplicateCredentialException extends RuntimeException implements HttpException
{
    public function __construct()
    {
        parent::__construct('A WebAuthn credential with this ID is already registered.');
    }

    public function getStatus(): HttpStatus
    {
        return HttpStatus::CONFLICT;
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Authentication\Exception;

use RuntimeException;

/** Internal signal that the account became inactive during login completion. */
final class WebAuthnLoginAccountUnavailableException extends RuntimeException
{
}

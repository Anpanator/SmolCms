<?php

declare(strict_types=1);

namespace SmolCms\Exception;

use RuntimeException;

/** Internal control-flow exception for a failed assertion/counter claim. */
final class WebAuthnAssertionUpdateException extends RuntimeException
{
}

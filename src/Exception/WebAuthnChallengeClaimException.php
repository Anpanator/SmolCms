<?php

declare(strict_types=1);

namespace SmolCms\Exception;

use RuntimeException;

/** Internal control-flow exception used to roll back a lost challenge claim. */
final class WebAuthnChallengeClaimException extends RuntimeException
{
}

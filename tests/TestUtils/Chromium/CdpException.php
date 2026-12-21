<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\Chromium;

use RuntimeException;

/** Raised when Chromium or its Chrome DevTools Protocol pipe reports a failure. */
final class CdpException extends RuntimeException
{
}

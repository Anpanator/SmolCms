<?php

declare(strict_types=1);

namespace SmolCms\Service\File;

use InvalidArgumentException;

/**
 * Holds an acquired advisory file lock. Call release() in a finally block; the
 * destructor only exists as a safety net for abandoned handles.
 */
final class FileLock
{
    /** @var resource|null */
    private mixed $handle;

    public function __construct(mixed $handle)
    {
        if (!is_resource($handle)) {
            throw new InvalidArgumentException('A file lock requires an open stream resource.');
        }
        $this->handle = $handle;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }

        set_error_handler(static fn(): bool => true);
        try {
            if (is_resource($this->handle)) {
                flock($this->handle, LOCK_UN);
                fclose($this->handle);
            }
        } finally {
            restore_error_handler();
            $this->handle = null;
        }
    }

    public function isHeld(): bool
    {
        return $this->handle !== null;
    }

    public function __destruct()
    {
        $this->release();
    }
}

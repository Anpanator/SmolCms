<?php
declare(strict_types=1);

namespace SmolCms\Service\Core\Session;

use SmolCms\Service\DB\SessionEntityService;

/**
 * Request-local binding between an authenticated PHP session and the user's
 * persistent logout generation. The generation itself lives in the session
 * data; this service also supplies the guard used by the database session
 * handler before it writes a changed or newly rotated identifier.
 */
class SessionSecurityService
{
    private ?int $userId = null;
    private int $logoutGeneration = 0;
    private bool $authenticated = false;
    private bool $invalidated = false;
    private ?bool $current = null;

    public function __construct(private SessionEntityService $sessionEntityService)
    {
    }

    public function bind(int $userId, int $logoutGeneration): void
    {
        $this->userId = $userId;
        $this->logoutGeneration = $logoutGeneration;
        $this->authenticated = true;
        $this->invalidated = false;
        $this->current = null;
    }

    public function clear(): void
    {
        $this->userId = null;
        $this->logoutGeneration = 0;
        $this->authenticated = false;
        $this->invalidated = false;
        $this->current = null;
    }

    public function invalidate(): void
    {
        $this->invalidated = true;
        $this->current = false;
    }

    public function isInvalidated(): bool
    {
        return $this->invalidated;
    }

    public function isAuthenticated(): bool
    {
        return $this->authenticated;
    }

    public function getUserId(): ?int
    {
        return $this->userId;
    }

    public function getLogoutGeneration(): int
    {
        return $this->logoutGeneration;
    }

    public function currentGeneration(int $userId): ?int
    {
        return $this->sessionEntityService->getLogoutGeneration($userId);
    }

    public function isCurrent(bool $fresh = false): bool
    {
        if ($this->invalidated) {
            return false;
        }
        if (!$this->authenticated) {
            return true;
        }
        $userId = $this->userId;
        if ($userId === null) {
            return false;
        }
        if ($fresh || $this->current === null) {
            $this->current = $this->currentGeneration($userId) === $this->logoutGeneration;
        }

        return $this->current;
    }
}

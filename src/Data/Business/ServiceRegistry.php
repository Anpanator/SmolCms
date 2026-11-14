<?php

declare(strict_types=1);

namespace SmolCms\Data\Business;


use SmolCms\Exception\ServiceConflictException;

class ServiceRegistry
{
    /** @var array<string, object> */
    private array $services = [];

    private bool $frozen = false;

    public function addService(string $serviceKey, object $service): void
    {
        if (isset($this->services[$serviceKey])) {
            throw new ServiceConflictException('Service is already registered');
        }
        if ($this->frozen) {
            throw new ServiceConflictException(
                "Service registry is frozen; cannot add service '$serviceKey'."
            );
        }
        $this->services[$serviceKey] = $service;
    }

    public function getService(string $serviceKey): ?object
    {
        return $this->services[$serviceKey] ?? null;
    }

    /**
     * Rejects all later additions. Existing services stay resolvable.
     */
    public function freeze(): void
    {
        $this->frozen = true;
    }

    public function isFrozen(): bool
    {
        return $this->frozen;
    }
}

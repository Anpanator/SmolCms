<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

/**
 * Narrow view of the service container for code that must stay independent of
 * ServiceBuilder, such as validation attributes that need a service to check a
 * value against persisted data.
 */
interface ServiceResolver
{
    /**
     * @param string $identifier
     * @return object
     */
    public function getService(string $identifier): object;
}

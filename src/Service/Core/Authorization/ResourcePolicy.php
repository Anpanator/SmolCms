<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Authorization;

use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\Request;

/**
 * Decides whether the current caller may access one identified resource.
 *
 * Policies are resolved from the service container and invoked by
 * AuthorizationPreControllerAction for handlers carrying #[AuthorizedResource].
 * They receive null for anonymous callers. A policy only decides whether an
 * existing resource is accessible; a missing resource normally stays the
 * handler's responsibility so the route can keep returning 404.
 */
interface ResourcePolicy
{
    public function canAccess(int $resourceId, ?SessionUserData $user, Request $request): bool;
}

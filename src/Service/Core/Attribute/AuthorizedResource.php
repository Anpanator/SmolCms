<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Attribute;

use Attribute;
use SmolCms\Service\Core\Authorization\ResourcePolicy;

/**
 * Declares a resource-level authorization check for a handler.
 *
 * The pre-controller authorization action reads the configured request
 * parameter (path arguments, then query, then post), resolves the policy from
 * the service container, and returns 403 when the policy denies access.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class AuthorizedResource
{
    /**
     * @param string $resourceIdParam Request/path parameter holding the resource id.
     * @param class-string<ResourcePolicy> $policy Policy service class.
     */
    public function __construct(
        public string $resourceIdParam,
        public string $policy,
    ) {
    }
}

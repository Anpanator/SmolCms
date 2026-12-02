<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use LogicException;
use SmolCms\Service\Core\ServiceResolver;

/**
 * Resolver for rules that must not need a service: any lookup fails the test.
 */
final readonly class TestServiceResolver implements ServiceResolver
{
    public function getService(string $identifier): object
    {
        throw new LogicException("No service '$identifier' was expected to be resolved.");
    }
}

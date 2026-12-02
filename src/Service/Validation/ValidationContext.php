<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation;

use SmolCms\Service\Core\ServiceResolver;

/**
 * Handed to every property rule together with the value under validation.
 *
 * It gives stateless attribute instances access to the object being validated
 * (for rules that compare sibling properties) and to application services
 * (for rules that must consult persisted data). Services are resolved lazily,
 * so a rule that does not need one never touches the container.
 */
final readonly class ValidationContext
{
    public function __construct(
        public object $object,
        private ServiceResolver $serviceResolver,
    ) {
    }

    /**
     * @template T of object
     * @param class-string<T> $identifier
     * @return T
     */
    public function service(string $identifier): object
    {
        return $this->serviceResolver->getService($identifier);
    }
}

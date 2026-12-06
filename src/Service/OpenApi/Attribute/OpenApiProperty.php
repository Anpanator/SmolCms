<?php

declare(strict_types=1);

namespace SmolCms\Service\OpenApi\Attribute;

use Attribute;

/**
 * Optional schema metadata for a request property. Request DTOs do not need
 * this attribute; the generator derives types and constraints from the PHP
 * type and the validation attributes.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class OpenApiProperty
{
    public function __construct(
        public ?string $description = null,
        public ?string $format = null,
    ) {
    }
}

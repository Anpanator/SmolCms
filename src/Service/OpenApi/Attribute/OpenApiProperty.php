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
        /** OpenAPI query serialization style, for example `deepObject`. */
        public ?string $style = null,
        /** When set, the property is documented as an object with this value type. */
        public ?string $additionalPropertiesType = null,
        /** Complete schema override for structured payloads. */
        public ?array $schema = null,
    ) {
    }
}

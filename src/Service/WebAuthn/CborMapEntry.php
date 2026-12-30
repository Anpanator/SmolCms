<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/** One entry of a decoded CBOR map, preserving typed key and value nodes. */
final readonly class CborMapEntry
{
    public function __construct(
        #[SensitiveParameter] public CborValue $key,
        #[SensitiveParameter] public CborValue $value,
    ) {
    }
}

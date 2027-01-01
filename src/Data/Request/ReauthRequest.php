<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SensitiveParameter;
use SmolCms\Service\Validation\Attribute\ValidateNoNullBytes;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;
use SmolCms\Service\Validation\Attribute\ValidateStringSizeBytes;
use SmolCms\Service\Validation\Attribute\ValidateWebAuthnAssertion;

readonly class ReauthRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[SensitiveParameter]
        #[ValidateNoNullBytes]
        #[ValidateStringSize(minLength: 10, maxLength: 72)]
        #[ValidateStringSizeBytes(max: 72)]
        #[ValidateNotNull]
        public ?string $password,
        #[SensitiveParameter]
        #[ValidateWebAuthnAssertion]
        public ?array $credential = null,
    ) {
        parent::__construct($rawRequest);
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SensitiveParameter;
use SmolCms\Service\Validation\Attribute\ValidateNoNullBytes;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateSameAs;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;
use SmolCms\Service\Validation\Attribute\ValidateStringSizeBytes;

readonly class ChangePasswordRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[SensitiveParameter]
        #[ValidateNoNullBytes]
        #[ValidateStringSize(minLength: 10, maxLength: 72)]
        #[ValidateStringSizeBytes(max: 72)]
        #[ValidateNotNull]
        public ?string $newPassword,
        #[SensitiveParameter]
        #[ValidateSameAs(property: 'newPassword')]
        #[ValidateNoNullBytes]
        #[ValidateStringSize(minLength: 10, maxLength: 72)]
        #[ValidateStringSizeBytes(max: 72)]
        #[ValidateNotNull]
        public ?string $newPasswordRepeat,
    ) {
        parent::__construct($rawRequest);
    }
}

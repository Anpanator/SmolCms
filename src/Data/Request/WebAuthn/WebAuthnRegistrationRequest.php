<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\WebAuthn;

use SensitiveParameter;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;
use SmolCms\Service\Validation\Attribute\ValidateWebAuthnRegistration;
use SmolCms\Service\WebAuthn\WebAuthnLimits;

readonly class WebAuthnRegistrationRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateStringSize(
            minLength: 1,
            maxLength: WebAuthnLimits::MAX_CREDENTIAL_NAME_LENGTH,
            trim: true,
        )]
        public ?string $name = null,
        #[ValidateNotNull]
        #[ValidateWebAuthnRegistration]
        #[SensitiveParameter]
        public ?array $credential = null,
    ) {
        parent::__construct($rawRequest);
    }
}

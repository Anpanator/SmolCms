<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Data\Request\Attribute\FromBody;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateWebAuthnAssertion;

readonly class LoginWebAuthnRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromBody]
        #[ValidateNotNull]
        #[ValidateWebAuthnAssertion]
        public ?array $assertion,
    ) {
        parent::__construct($rawRequest);
    }
}

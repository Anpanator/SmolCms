<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use SensitiveParameter;
use SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationPayload;
use SmolCms\Service\Validation\ValidationContext;

/** Validates the WebAuthn registration credential JSON payload. */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateWebAuthnRegistration implements PropertyValidationAttribute
{
    public function validate(#[SensitiveParameter] mixed $value, ValidationContext $context): bool
    {
        try {
            WebAuthnRegistrationPayload::parse($value);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function getErrorMessage(): string
    {
        return 'WebAuthn registration payload is invalid.';
    }
}

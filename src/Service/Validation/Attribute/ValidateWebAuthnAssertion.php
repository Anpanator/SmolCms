<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use SensitiveParameter;
use SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload;
use SmolCms\Service\Validation\ValidationContext;

/** Validates the optional WebAuthn assertion JSON credential payload. */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateWebAuthnAssertion implements PropertyValidationAttribute
{
    public function validate(#[SensitiveParameter] mixed $value, ValidationContext $context): bool
    {
        try {
            WebAuthnAssertionPayload::parse($value);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function getErrorMessage(): string
    {
        return 'WebAuthn assertion payload is invalid.';
    }
}

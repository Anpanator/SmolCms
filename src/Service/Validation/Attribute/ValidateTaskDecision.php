<?php
declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use SmolCms\Data\Request\Project\TaskDecisionPayload;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Validates the optional nested decision payload on comment creation.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateTaskDecision implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        try {
            TaskDecisionPayload::parse($value);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function getErrorMessage(): string
    {
        return 'Decision payload is invalid.';
    }
}

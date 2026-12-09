<?php
declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Rejects a request body that tries to attach or change decision data after
 * creation. The raw request is inspected so an explicit `decision: null` is
 * still rejected; the mapped property cannot distinguish absent from null.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateDecisionAbsent implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        $postParams = $context->object->rawRequest->postParams ?? [];
        return !array_key_exists('decision', $postParams);
    }

    public function getErrorMessage(): string
    {
        return 'Decision data is creation-only.';
    }
}

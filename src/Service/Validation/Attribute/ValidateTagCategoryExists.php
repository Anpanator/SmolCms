<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Tag\TagName;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts the name of an existing tag category (case-insensitive, as tag
 * creation resolves it). The category is looked up through TagService, which
 * the rule obtains from the ValidationContext; attributes are created by
 * reflection and cannot take the service as a constructor dependency.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateTagCategoryExists implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_string($value) || !TagName::isValidCategory($value)) {
            return false;
        }
        $tagService = $context->service(TagService::class);
        return $tagService->categoryExists($value);
    }

    public function getErrorMessage(): string
    {
        return 'Value must be the name of an existing tag category.';
    }
}

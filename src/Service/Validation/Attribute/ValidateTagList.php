<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Tag\TagName;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Accepts a comma-separated tag list in which every non-empty entry is a
 * well-formed tag name and at least one entry remains. Empty entries are
 * ignored, as the handlers skip them too.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateTagList implements PropertyValidationAttribute
{
    public function __construct(private bool $allowReserved = false)
    {
    }

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_string($value)) {
            return false;
        }

        $tags = TagName::split($value);
        foreach ($tags as $tag) {
            $valid = $this->allowReserved ? TagName::isValid($tag) : TagName::isValidWritable($tag);
            if (!$valid) {
                return false;
            }
        }
        return $tags !== [];
    }

    public function getErrorMessage(): string
    {
        return 'Tag list must contain at least one tag and every tag must be a valid tag name.';
    }
}

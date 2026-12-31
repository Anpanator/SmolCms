<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Tag\TagName;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Validates a comma-separated blacklist of tag names, including reserved meta
 * tag names and meta-tag filter expressions. Empty entries are ignored and an
 * empty list is allowed so users can clear their blacklist.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateBlacklistedTags implements PropertyValidationAttribute
{
    public function __construct(private int $maxCount)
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
        if (count($tags) > $this->maxCount) {
            return false;
        }
        foreach ($tags as $tag) {
            if (!TagName::isValid($tag)) {
                return false;
            }
        }
        return true;
    }

    public function getErrorMessage(): string
    {
        return "Blacklisted tags may contain at most {$this->maxCount} valid tag names.";
    }
}

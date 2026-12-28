<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Data\Constant\ShareLinkLimits;
use SmolCms\Data\Constant\ShareLinkPage;
use SmolCms\Service\ShareLink\ShareLinkPageRegistry;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Requires share-link parameters to be a flat associative map of bounded,
 * valid string keys and values that the selected page policy accepts.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ValidateShareLinkParameters implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_array($value)
            || array_is_list($value)
            || count($value) > ShareLinkLimits::MAX_PARAMETERS) {
            return false;
        }
        foreach ($value as $key => $item) {
            if (!is_string($key)
                || $key === ''
                || !mb_check_encoding($key, 'UTF-8')
                || mb_strlen($key, 'UTF-8') > ShareLinkLimits::MAX_PARAMETER_KEY_LENGTH) {
                return false;
            }
            if (!is_string($item)
                || $item === ''
                || !mb_check_encoding($item, 'UTF-8')
                || mb_strlen($item, 'UTF-8') > ShareLinkLimits::MAX_PARAMETER_VALUE_LENGTH) {
                return false;
            }
        }

        $object = $context->object;
        if (!property_exists($object, 'page')) {
            return false;
        }
        $page = $object->page;
        $pageKey = $page instanceof ShareLinkPage
            ? $page
            : (is_string($page) ? ShareLinkPage::tryFrom($page) : null);
        if ($pageKey === null) {
            return false;
        }
        $registry = $context->service(ShareLinkPageRegistry::class);

        return $registry->normalizeParameters($pageKey, $value) !== null;
    }

    public function getErrorMessage(): string
    {
        return 'Share link parameters must be a valid string map accepted by the selected page.';
    }
}

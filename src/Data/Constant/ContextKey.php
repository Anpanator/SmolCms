<?php
declare(strict_types=1);

namespace SmolCms\Data\Constant;

/**
 * Used to store contextual data in the application's context. The type()
 * value must match a gettype() return value: "string", "integer", "double",
 * "boolean", "array", or "object".
 *
 * This is a pure enum because PHP 8.5 rejects duplicate backed values and
 * several context keys share the same value type.
 */
enum ContextKey
{
    case PAGE_TITLE;
    case AUTHENTICATED_VIA_API;
    case REQUEST_ID;

    public function type(): string
    {
        return match ($this) {
            self::PAGE_TITLE,
            self::REQUEST_ID => 'string',
            self::AUTHENTICATED_VIA_API => 'boolean',
        };
    }
}

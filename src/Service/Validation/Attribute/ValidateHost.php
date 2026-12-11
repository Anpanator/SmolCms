<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use Attribute;
use SmolCms\Service\Validation\ValidationContext;

/**
 * Class ValidateHost
 * @package SmolCms\Service\Validation\Attribute
 *
 * Will check if a host is a valid value. By default, IPv4, IPv6 and domains are all allowed.
 * Pass the type to restrict to particular types. Types may be combined with bitwise OR operator.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
readonly class ValidateHost implements PropertyValidationAttribute
{
    public const ALLOW_ALL = PHP_INT_MAX;
    public const IPV4 = 1;
    public const IPV6 = 2;
    public const DOMAIN = 4;

    /**
     * ValidateHost constructor.
     * @param int $type
     */
    public function __construct(
        private int $type = self::ALLOW_ALL
    ) {
    }

    public function validate(mixed $value, ValidationContext $context): bool
    {
        if ($value === null) {
            return true;
        }

        if (!is_string($value)) {
            return false;
        }

        // parse_url() returns IPv6 literals in URL form (`[::1]`); accept that
        // form as well as the bare address.
        if (str_starts_with($value, '[') && str_ends_with($value, ']')) {
            $value = substr($value, 1, -1);
        }

        $isValid = false;
        if (($this->type & self::IPV4) === self::IPV4) {
            $isValid = $isValid || filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        }

        if (($this->type & self::IPV6) === self::IPV6) {
            $isValid = $isValid || filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
        }

        if (($this->type & self::DOMAIN) === self::DOMAIN) {
            $isValid = $isValid || filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
        }
        return (bool)$isValid;
    }

    public function getErrorMessage(): string
    {
        return 'Value must be a valid hostname, IPv4 or IPv6 address.';
    }
}
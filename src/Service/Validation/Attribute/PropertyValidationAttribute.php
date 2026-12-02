<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation\Attribute;

use SmolCms\Service\Validation\ValidationContext;

/**
 * Interface ValidationAttribute
 * @package SmolCms\Service\Validation\Attribute
 *
 * Interface for any attribute that supports property validation.
 * @see \SmolCms\Service\Validation\Validator
 */
interface PropertyValidationAttribute extends ValidationAttribute
{
    /**
     * Attribute instances are created by reflection and therefore cannot take
     * constructor dependencies; everything a rule needs beyond its arguments
     * arrives through $context.
     *
     * @param mixed $value The value to validate
     */
    public function validate(mixed $value, ValidationContext $context): bool;
}

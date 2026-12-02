<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use stdClass;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\ValidationContext;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;

abstract class PropertyValidationAttributeTestCase extends SimpleTestCase
{
    protected PropertyValidationAttribute $propertyValidationAttribute;

    public function testValidate_successNullValueReturnsTrue()
    {
        $result = $this->validate($this->propertyValidationAttribute, null);
        self::assertTrue($result, 'Validation should succeed with value null');
    }

    /**
     * Validates with a context whose resolver fails on use, which is what a rule
     * without service dependencies requires.
     */
    protected function validate(PropertyValidationAttribute $attribute, mixed $value, ?object $object = null): bool
    {
        return $attribute->validate($value, new ValidationContext($object ?? new stdClass(), new TestServiceResolver()));
    }
}

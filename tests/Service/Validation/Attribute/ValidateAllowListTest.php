<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateAllowList;

class ValidateAllowListTest extends PropertyValidationAttributeTestCase
{
    public function testValidate_successWithAllowedValue()
    {
        $validateAllowList = new ValidateAllowList(['ALLOWED1', true, "ALLOWED3", 3]);
        $result = $this->validate($validateAllowList, 3);
        self::assertTrue($result);
    }

    public function testValidate_failureWithNotAllowedValue()
    {
        $validateAllowList = new ValidateAllowList(['ALLOWED1', true, "ALLOWED3", 3]);
        $result = $this->validate($validateAllowList, 9999);
        self::assertFalse($result);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateAllowList([]);
    }
}

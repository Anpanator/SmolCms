<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use stdClass;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\ValidationContext;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;

class ValidateNotNullTest extends SimpleTestCase
{
    private ValidateNotNull $validateNotNull;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validateNotNull = new ValidateNotNull();
    }


    public function testValidate_successNonNullValue()
    {
        self::assertTrue($this->validate("NOT NULL"));
    }

    public function testValidate_successNullValue()
    {
        self::assertFalse($this->validate(null));
    }

    private function validate(mixed $value): bool
    {
        return $this->validateNotNull->validate($value, new ValidationContext(new stdClass(), new TestServiceResolver()));
    }
}

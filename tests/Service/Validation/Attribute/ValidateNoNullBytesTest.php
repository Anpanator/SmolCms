<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateNoNullBytes;

class ValidateNoNullBytesTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateNoNullBytes();
    }

    public function testAcceptsStringsWithoutNulBytes(): void
    {
        self::assertTrue($this->validate($this->propertyValidationAttribute, ''));
        self::assertTrue($this->validate($this->propertyValidationAttribute, 'long-enough-password'));
        self::assertTrue($this->validate($this->propertyValidationAttribute, ' ä😀 '));
    }

    public function testRejectsStringsContainingNulBytes(): void
    {
        self::assertFalse($this->validate($this->propertyValidationAttribute, "\0abcdefghi"));
        self::assertFalse($this->validate($this->propertyValidationAttribute, "abc\0defghi"));
        self::assertFalse($this->validate($this->propertyValidationAttribute, "abcdefghi\0"));
    }

    public function testRejectsNonStringValues(): void
    {
        self::assertFalse($this->validate($this->propertyValidationAttribute, ['abcdefghi']));
    }

    public function testErrorMessageDescribesNulRejection(): void
    {
        self::assertSame(
            'Value must not contain NUL bytes.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }
}

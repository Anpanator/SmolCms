<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateIntegerString;

class ValidateIntegerStringTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateIntegerString(min: 1, max: 10);
    }

    public function testValidateAcceptsValueWithinRangeAndLeadingZeroes(): void
    {
        self::assertTrue($this->validate($this->propertyValidationAttribute, '00010'));
    }

    public function testValidateRejectsZeroOutsideRange(): void
    {
        self::assertFalse($this->validate($this->propertyValidationAttribute, '000'));
    }

    public function testValidateRejectsNonIntegerStringsAndOverflow(): void
    {
        self::assertFalse($this->validate($this->propertyValidationAttribute, '-1'));
        self::assertFalse($this->validate($this->propertyValidationAttribute, '1.5'));
        self::assertFalse($this->validate($this->propertyValidationAttribute, '11'));
        self::assertFalse($this->validate($this->propertyValidationAttribute, '999999999999999999999999'));
        self::assertFalse($this->validate($this->propertyValidationAttribute, '000' . PHP_INT_MAX . '0'));
    }

    public function testValidateRejectsWhitespaceAndJsonIntegerValues(): void
    {
        self::assertFalse($this->validate($this->propertyValidationAttribute, ' 10'));
        self::assertFalse($this->validate($this->propertyValidationAttribute, '10 '));
        self::assertFalse($this->validate($this->propertyValidationAttribute, '00010 '));
        self::assertFalse($this->validate($this->propertyValidationAttribute, 10));
    }

    public function testGetErrorMessageDescribesConfiguredBounds(): void
    {
        self::assertSame(
            'Value must be an integer string between 1 and 10.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }
}

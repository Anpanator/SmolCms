<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\UserState;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;

class ValidateEnumValueTest extends PropertyValidationAttributeTestCase
{
    private ValidateEnumValue $intBacked;

    private ValidateEnumValue $stringBacked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateEnumValue(AccessLevel::class);
        $this->intBacked = new ValidateEnumValue(AccessLevel::class);
        $this->stringBacked = new ValidateEnumValue(UserState::class);
    }

    public function testAcceptsEveryBackingValueOfTheEnum(): void
    {
        foreach (AccessLevel::cases() as $case) {
            self::assertTrue($this->validate($this->intBacked, $case->value));
        }
        foreach (UserState::cases() as $case) {
            self::assertTrue($this->validate($this->stringBacked, $case->value));
        }
    }

    public function testRejectsValuesWithoutACaseAndWrongTypes(): void
    {
        self::assertFalse($this->validate($this->intBacked, 999));
        self::assertFalse($this->validate($this->intBacked, '100'), 'backing values are compared strictly');
        self::assertFalse($this->validate($this->intBacked, 100.0));
        self::assertFalse($this->validate($this->stringBacked, 'Active'));
        self::assertFalse($this->validate($this->stringBacked, 'deleted'));
    }

    public function testErrorMessageListsTheCases(): void
    {
        self::assertSame('Value must be one of: 100, 200, 300, 400, 500, 600', $this->intBacked->getErrorMessage());
        self::assertSame('Value must be one of: active, disabled, banned', $this->stringBacked->getErrorMessage());
    }
}

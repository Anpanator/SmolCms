<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateDifferentFrom;
use stdClass;

class ValidateDifferentFromTest extends PropertyValidationAttributeTestCase
{
    private ValidateDifferentFrom $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attribute = new ValidateDifferentFrom('stateId');
        $this->propertyValidationAttribute = $this->attribute;
    }

    public function testAcceptsDifferentValues(): void
    {
        self::assertTrue($this->validateAgainst(6, 5));
        self::assertTrue($this->validateAgainst('0006', '5'));
        self::assertTrue($this->validateAgainst('abc', 'def'));
    }

    public function testRejectsEqualValuesAndNormalizedPositiveIds(): void
    {
        self::assertFalse($this->validateAgainst(5, 5));
        self::assertFalse($this->validateAgainst(5, '5'));
        self::assertFalse($this->validateAgainst('05', 5));
        self::assertFalse($this->validateAgainst('0005', '05'));
        self::assertFalse($this->validateAgainst('abc', 'abc'));
    }

    public function testIgnoresNullValues(): void
    {
        self::assertTrue($this->validateAgainst(null, 5));
        self::assertTrue($this->validateAgainst(5, null));
    }

    public function testRejectsNonMissingValueWhenSiblingPropertyIsAbsent(): void
    {
        self::assertFalse($this->validate($this->attribute, 5, new stdClass()));
    }

    public function testErrorMessage(): void
    {
        self::assertSame('Value must differ from stateId.', $this->attribute->getErrorMessage());
    }

    private function validateAgainst(mixed $value, mixed $stateId): bool
    {
        $object = new class($stateId) {
            public function __construct(public mixed $stateId)
            {
            }
        };

        return $this->validate($this->attribute, $value, $object);
    }
}

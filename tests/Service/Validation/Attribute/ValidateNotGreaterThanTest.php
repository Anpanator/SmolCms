<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateNotGreaterThan;
use stdClass;

class ValidateNotGreaterThanTest extends PropertyValidationAttributeTestCase
{
    private ValidateNotGreaterThan $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attribute = new ValidateNotGreaterThan('priorityMax');
        $this->propertyValidationAttribute = $this->attribute;
    }

    public function testAcceptsEqualAndSmallerValues(): void
    {
        self::assertTrue($this->validateAgainst('5', '5'));
        self::assertTrue($this->validateAgainst('4', '5'));
        self::assertTrue($this->validateAgainst('0005', 5));
        self::assertTrue($this->validateAgainst(4, '5'));
    }

    public function testRejectsGreaterValues(): void
    {
        self::assertFalse($this->validateAgainst('6', '5'));
        self::assertFalse($this->validateAgainst('0006', '5'));
        self::assertFalse($this->validateAgainst(6, 5));
    }

    public function testIgnoresNullAndMalformedSiblingValuesForThisRule(): void
    {
        self::assertTrue($this->validateAgainst(null, '5'));
        self::assertTrue($this->validateAgainst('5', null));
        self::assertTrue($this->validateAgainst('5', 'malformed'));
        self::assertTrue($this->validateAgainst('malformed', '5'));
        self::assertTrue($this->validateAgainst('5', ' 4'));
    }

    public function testRejectsNonMissingValueWhenSiblingPropertyIsAbsent(): void
    {
        self::assertFalse($this->validate($this->attribute, '5', new stdClass()));
    }

    public function testErrorMessage(): void
    {
        self::assertSame(
            'Value must not be greater than priorityMax.',
            $this->attribute->getErrorMessage(),
        );
    }

    private function validateAgainst(mixed $value, mixed $priorityMax): bool
    {
        $object = new class($priorityMax) {
            public function __construct(public mixed $priorityMax)
            {
            }
        };

        return $this->validate($this->attribute, $value, $object);
    }
}

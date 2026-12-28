<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateDateNotBefore;
use SmolCms\Service\Validation\ValidationContext;
use SmolCms\TestUtils\TestServices\TestServiceResolver;
use stdClass;

class ValidateDateNotBeforeTest extends PropertyValidationAttributeTestCase
{
    private ValidateDateNotBefore $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attribute = new ValidateDateNotBefore('startDate');
        $this->propertyValidationAttribute = $this->attribute;
    }

    public function testAcceptsEqualAndLaterDates(): void
    {
        self::assertTrue($this->validateAgainst('2026-05-01', '2026-05-01'));
        self::assertTrue($this->validateAgainst('2026-04-30', '2026-05-01'));
    }

    public function testRejectsAnEarlierEndDate(): void
    {
        self::assertFalse($this->validateAgainst('2026-05-02', '2026-05-01'));
    }

    public function testIgnoresMissingOrMalformedSiblingValuesForThisRule(): void
    {
        self::assertTrue($this->validateAgainst('2026-05-01', null));
        self::assertTrue($this->validateAgainst('2026-05-01', '2026-02-30'));
        self::assertTrue($this->validateAgainst(null, '2026-05-01'));
    }

    public function testRejectsNonMissingValueWhenSiblingPropertyIsAbsent(): void
    {
        self::assertFalse($this->attribute->validate(
            '2026-05-01',
            new ValidationContext(new stdClass(), new TestServiceResolver()),
        ));
    }

    public function testErrorMessage(): void
    {
        self::assertSame('Value must not be earlier than startDate.', $this->attribute->getErrorMessage());
    }

    private function validateAgainst(?string $startDate, ?string $endDate): bool
    {
        $object = new class($startDate, $endDate) {
            public function __construct(
                public ?string $startDate,
                public ?string $endDate,
            ) {
            }
        };

        return $this->validate($this->attribute, $endDate, $object);
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateAnnualDay;

class ValidateAnnualDayTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateAnnualDay();
    }

    public function testAcceptsValidAnnualDaysIncludingLeapDay(): void
    {
        self::assertTrue($this->validate($this->propertyValidationAttribute, 29, self::transaction('annually', 2, 29)));
        self::assertTrue($this->validate($this->propertyValidationAttribute, 31, self::transaction('annually', 1, 31)));
        self::assertTrue($this->validate($this->propertyValidationAttribute, 30, self::transaction('annually', 4, 30)));
    }

    public function testRejectsImpossibleAnnualDays(): void
    {
        self::assertFalse($this->validate($this->propertyValidationAttribute, 30, self::transaction('annually', 2, 30)));
        self::assertFalse($this->validate($this->propertyValidationAttribute, 31, self::transaction('annually', 4, 31)));
        self::assertFalse($this->validate($this->propertyValidationAttribute, 31, self::transaction('annually', 6, 31)));
    }

    public function testIgnoresNonAnnualTransactions(): void
    {
        self::assertTrue($this->validate(
            $this->propertyValidationAttribute,
            31,
            self::transaction('monthly', null, 31),
        ));
        self::assertTrue($this->validate(
            $this->propertyValidationAttribute,
            31,
            self::transaction('weekly', null, 31),
        ));
    }

    public function testErrorMessage(): void
    {
        self::assertSame(
            'Day must be a valid day for the selected month.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }

    private static function transaction(string $interval, ?int $month, ?int $dayOfMonth): object
    {
        return new class($interval, $dayOfMonth, $month) {
            public function __construct(
                public string $interval,
                public ?int $dayOfMonth,
                public ?int $month,
            ) {
            }
        };
    }
}

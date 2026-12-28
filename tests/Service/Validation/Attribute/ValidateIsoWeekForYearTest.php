<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateIsoWeekForYear;

class ValidateIsoWeekForYearTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateIsoWeekForYear();
    }

    public function testAcceptsWeeksThatExistInTheIsoYear(): void
    {
        self::assertTrue($this->validate($this->propertyValidationAttribute, '53', self::year('2026')));
        self::assertTrue($this->validate($this->propertyValidationAttribute, '52', self::year('2025')));
    }

    public function testRejectsWeek53InAFiftyTwoWeekYear(): void
    {
        self::assertFalse($this->validate($this->propertyValidationAttribute, '53', self::year('2025')));
    }

    public function testIgnoresMissingOrOutOfRangeValuesForThisRule(): void
    {
        self::assertTrue($this->validate($this->propertyValidationAttribute, null, self::year('2025')));
        self::assertTrue($this->validate($this->propertyValidationAttribute, '54', self::year('2025')));
        self::assertTrue($this->validate($this->propertyValidationAttribute, 'abc', self::year('2025')));
        self::assertTrue($this->validate($this->propertyValidationAttribute, '53', self::year('10000')));
    }

    public function testErrorMessage(): void
    {
        self::assertSame(
            'ISO week must exist in the selected ISO year.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }

    private static function year(string $year): object
    {
        return new class($year) {
            public function __construct(
                public ?string $year,
            ) {
            }
        };
    }
}

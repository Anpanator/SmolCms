<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateCalendarDate;

class ValidateCalendarDateTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateCalendarDate();
    }

    public function testAcceptsRealCalendarDates(): void
    {
        self::assertTrue($this->validate($this->propertyValidationAttribute, '2026-12-31'));
        self::assertTrue($this->validate($this->propertyValidationAttribute, '2024-02-29'));
        self::assertTrue($this->validate($this->propertyValidationAttribute, '2000-02-29'));
        self::assertTrue($this->validate($this->propertyValidationAttribute, '0000-01-01'));
        self::assertTrue($this->validate($this->propertyValidationAttribute, '9999-12-31'));
    }

    public function testRejectsImpossibleAndMalformedDates(): void
    {
        foreach ([
            '2026-02-29',
            '1900-02-29',
            '2026-04-31',
            '2026-13-01',
            '2026-00-10',
            '2026-01-00',
            '2026-1-1',
            '2026/01/01',
            '2026-01-01 12:00:00',
            "2026-01-01\n",
            '10000-01-01',
            '',
            20260101,
        ] as $value) {
            self::assertFalse($this->validate($this->propertyValidationAttribute, $value), var_export($value, true));
        }
    }

    public function testErrorMessage(): void
    {
        self::assertSame(
            'Value must be a valid calendar date in YYYY-MM-DD format.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }
}

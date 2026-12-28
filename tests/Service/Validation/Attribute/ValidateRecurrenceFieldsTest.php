<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateRecurrenceFields;

class ValidateRecurrenceFieldsTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateRecurrenceFields();
    }

    public function testAcceptsEachValidRecurrenceShape(): void
    {
        foreach ([
            ['once', null, null, null],
            ['weekly', 1, null, null],
            ['monthly', null, 15, null],
            ['annually', null, 29, 2],
        ] as [$interval, $dayOfWeek, $dayOfMonth, $month]) {
            self::assertTrue($this->validate(
                $this->propertyValidationAttribute,
                $interval,
                self::transaction($interval, $dayOfWeek, $dayOfMonth, $month),
            ));
        }
    }

    public function testRejectsMissingAndForbiddenIntervalFields(): void
    {
        foreach ([
            ['once', 1, null, null],
            ['once', null, 1, null],
            ['once', null, null, 1],
            ['weekly', null, null, null],
            ['weekly', 1, 1, null],
            ['weekly', 1, null, 1],
            ['monthly', null, null, null],
            ['monthly', 1, 15, null],
            ['monthly', null, 15, 1],
            ['annually', null, 15, null],
            ['annually', null, null, 6],
            ['annually', 1, 15, 6],
        ] as [$interval, $dayOfWeek, $dayOfMonth, $month]) {
            self::assertFalse($this->validate(
                $this->propertyValidationAttribute,
                $interval,
                self::transaction($interval, $dayOfWeek, $dayOfMonth, $month),
            ), "$interval $dayOfWeek $dayOfMonth $month");
        }
    }

    public function testIgnoresMissingOrUnknownIntervalsForThisRule(): void
    {
        self::assertTrue($this->validate(
            $this->propertyValidationAttribute,
            'quarterly',
            self::transaction('quarterly'),
        ));
    }

    public function testErrorMessage(): void
    {
        self::assertSame(
            'Recurrence fields do not match the selected interval.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }

    private static function transaction(
        ?string $interval,
        ?int $dayOfWeek = null,
        ?int $dayOfMonth = null,
        ?int $month = null,
    ): object {
        return new class($interval, $dayOfWeek, $dayOfMonth, $month) {
            public function __construct(
                public ?string $interval,
                public ?int $dayOfWeek,
                public ?int $dayOfMonth,
                public ?int $month,
            ) {
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateSummaryPeriod;

class ValidateSummaryPeriodTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateSummaryPeriod();
    }

    public function testAcceptsMatchingPeriodParameters(): void
    {
        self::assertTrue($this->validate($this->propertyValidationAttribute, 'annual', self::request('annual')));
        self::assertTrue($this->validate($this->propertyValidationAttribute, 'monthly', self::request('monthly', '1')));
        self::assertTrue($this->validate($this->propertyValidationAttribute, 'weekly', self::request('weekly', null, '1')));
    }

    public function testRequiresAndRejectsPeriodParametersPerView(): void
    {
        foreach ([
            self::request('annual', '1'),
            self::request('annual', null, '1'),
            self::request('monthly'),
            self::request('monthly', null, '1'),
            self::request('monthly', '1', '1'),
            self::request('weekly'),
            self::request('weekly', '1'),
            self::request('weekly', '1', '1'),
        ] as $request) {
            self::assertFalse(
                $this->validate($this->propertyValidationAttribute, $request->view, $request),
            );
        }
    }

    public function testIgnoresMissingOrUnknownViewForThisRule(): void
    {
        self::assertTrue($this->validate($this->propertyValidationAttribute, 'quarterly', self::request('quarterly')));
    }

    public function testErrorMessage(): void
    {
        self::assertSame(
            'Summary period parameters must match the selected view.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }

    private static function request(string $view, ?string $month = null, ?string $week = null): object
    {
        return new class($view, $month, $week) {
            public function __construct(
                public ?string $view,
                public ?string $month,
                public ?string $week,
            ) {
            }
        };
    }
}

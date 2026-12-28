<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateOnceFrequency;

class ValidateOnceFrequencyTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateOnceFrequency();
    }

    public function testAcceptsOneTimeDefaultAndFrequencyOne(): void
    {
        self::assertTrue($this->validate($this->propertyValidationAttribute, null, self::transaction('once', null)));
        self::assertTrue($this->validate($this->propertyValidationAttribute, 1, self::transaction('once', 1)));
    }

    public function testAcceptsOtherIntervalsWithAnyFrequency(): void
    {
        self::assertTrue($this->validate($this->propertyValidationAttribute, 2, self::transaction('weekly', 2)));
    }

    public function testRejectsOneTimeFrequencyAboveOne(): void
    {
        self::assertFalse($this->validate($this->propertyValidationAttribute, 2, self::transaction('once', 2)));
    }

    public function testErrorMessage(): void
    {
        self::assertSame(
            'A one-time transaction must use frequency 1.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }

    private static function transaction(?string $interval, ?int $frequency): object
    {
        return new class($interval, $frequency) {
            public function __construct(
                public ?string $interval,
                public ?int $frequency,
            ) {
            }
        };
    }
}

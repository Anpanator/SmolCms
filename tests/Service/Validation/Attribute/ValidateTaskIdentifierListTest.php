<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Data\Request\Project\Attribute\ValidateTaskIdentifierList;

class ValidateTaskIdentifierListTest extends PropertyValidationAttributeTestCase
{
    private ValidateTaskIdentifierList $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attribute = new ValidateTaskIdentifierList();
        $this->propertyValidationAttribute = $this->attribute;
    }

    public function testAcceptsNumericAndProjectIds(): void
    {
        self::assertTrue($this->validate($this->attribute, [
            1,
            '2',
            '0007',
            'SMC-170',
            'smc-170',
            'A1-10',
            PHP_INT_MAX,
        ]));
        self::assertTrue($this->validate($this->attribute, []));
    }

    public function testRejectsNonListsAndMalformedIdentifiers(): void
    {
        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 1);
        foreach ([
            'scalar',
            ['id' => 1],
            [0],
            ['0'],
            ['000'],
            ['-1'],
            ['1.5'],
            [' 5'],
            ['5 '],
            ['abc'],
            ['SMC-'],
            ['SMC-0'],
            ['SMC-01'],
            ['SMC-1.2'],
            ['1SMC-1'],
            ['ABCDEFGHIJK-1'],
            ['SMC-1-1'],
            ['SMC-' . $overflow],
            [$overflow],
            [1.5],
            [true],
            [null],
            [['nested']],
        ] as $value) {
            self::assertFalse(
                $this->validate($this->attribute, $value),
                var_export($value, true),
            );
        }
    }

    public function testErrorMessage(): void
    {
        self::assertSame(
            'Value must be a list of positive numeric task IDs or canonical Project IDs.',
            $this->attribute->getErrorMessage(),
        );
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Data\Request\Project\Attribute\ValidateFieldValueMap;
use stdClass;

class ValidateFieldValueMapTest extends PropertyValidationAttributeTestCase
{
    private ValidateFieldValueMap $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attribute = new ValidateFieldValueMap();
        $this->propertyValidationAttribute = $this->attribute;
    }

    public function testAcceptsMapsOfPositiveFieldIdsToScalarOrNullValues(): void
    {
        self::assertTrue($this->validate($this->attribute, [
            1 => 'text',
            '0002' => 42,
            3 => 1.5,
            4 => true,
            5 => false,
            6 => null,
            7 => '',
        ]));
        self::assertTrue($this->validate($this->attribute, []));
    }

    public function testRejectsNonMapsInvalidKeysAndNestedValues(): void
    {
        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 1);
        foreach ([
            'scalar',
            [0 => 'value'],
            [-1 => 'value'],
            ['abc' => 'value'],
            ['' => 'value'],
            [$overflow => 'value'],
            [1 => ['nested']],
            [1 => new stdClass()],
            [1 => "\xFF"],
            [1 => "\xC3\x28"],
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
            'Field values must map positive integer field IDs to scalar or null values.',
            $this->attribute->getErrorMessage(),
        );
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Data\Request\Project\Attribute\ValidateTaskIdentifier;

class ValidateTaskIdentifierTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateTaskIdentifier();
    }

    public function testValidateAcceptsPositiveNumericIdsAndLeadingZeroes(): void
    {
        foreach ([1, PHP_INT_MAX, '1', '0007'] as $value) {
            self::assertTrue($this->validate($this->propertyValidationAttribute, $value), (string)$value);
        }
    }

    public function testValidateAcceptsCanonicalProjectIdsCaseInsensitively(): void
    {
        foreach (['SMC-170', 'SMC-1', 'smc-170', 'A1-10', 'ABCDEFGHIJ-9'] as $value) {
            self::assertTrue($this->validate($this->propertyValidationAttribute, $value), $value);
        }
    }

    public function testValidateRejectsMalformedOverflowAndNonPositiveIdentifiers(): void
    {
        foreach ([
            0,
            -1,
            '',
            '0',
            '000',
            '-1',
            '1.5',
            ' 5',
            '5 ',
            "5\n",
            'abc',
            'SMC-',
            'SMC-0',
            'SMC-01',
            'SMC-1.2',
            '1SMC-1',
            'ABCDEFGHIJK-1',
            'SMC-1-1',
            (string)PHP_INT_MAX . '0',
            'SMC-' . str_repeat('9', strlen((string)PHP_INT_MAX) + 1),
            1.5,
            true,
            [],
        ] as $value) {
            self::assertFalse($this->validate($this->propertyValidationAttribute, $value), var_export($value, true));
        }
    }

    public function testGetErrorMessageDescribesIdentifierForms(): void
    {
        self::assertSame(
            'Value must be a positive numeric task ID or canonical Project ID.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }
}

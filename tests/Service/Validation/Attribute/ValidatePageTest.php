<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidatePage;

class ValidatePageTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidatePage(itemsPerPage: 25);
    }

    public function testValidateAcceptsPositivePageWithinOffsetRange(): void
    {
        $maxPage = intdiv(PHP_INT_MAX, 25) + 1;

        self::assertTrue($this->validate($this->propertyValidationAttribute, '1'));
        self::assertTrue($this->validate($this->propertyValidationAttribute, '0001'));
        self::assertTrue($this->validate($this->propertyValidationAttribute, (string)$maxPage));
    }

    public function testValidateRejectsInvalidPageValues(): void
    {
        $maxPage = intdiv(PHP_INT_MAX, 25) + 1;

        self::assertFalse($this->validate($this->propertyValidationAttribute, '0'));
        self::assertFalse($this->validate($this->propertyValidationAttribute, '000'));
        self::assertFalse($this->validate($this->propertyValidationAttribute, '1.5'));
        self::assertFalse($this->validate($this->propertyValidationAttribute, 'abc'));
        self::assertFalse($this->validate($this->propertyValidationAttribute, ' 1'));
        self::assertFalse($this->validate($this->propertyValidationAttribute, '1 '));
        self::assertFalse($this->validate($this->propertyValidationAttribute, 1));
        self::assertFalse($this->validate($this->propertyValidationAttribute, (string)($maxPage + 1)));
    }

    public function testGetErrorMessageDescribesOffsetLimit(): void
    {
        self::assertSame(
            'Page must be a positive integer small enough for 25 items per page.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }
}

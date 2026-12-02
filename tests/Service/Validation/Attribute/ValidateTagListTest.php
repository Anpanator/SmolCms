<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Service\Validation\Attribute\ValidateTagList;

class ValidateTagListTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateTagList();
    }

    public function testValidateAcceptsWellFormedTagsAndIgnoresEmptyEntries(): void
    {
        self::assertTrue($this->validate($this->propertyValidationAttribute, ', first, , second'));
        self::assertTrue($this->validate($this->propertyValidationAttribute, '  Black   Thighhighs  '));
        self::assertTrue($this->validate($this->propertyValidationAttribute, str_repeat('x', TagInputLimits::MAX_TAG_LENGTH)));
    }

    public function testValidateRejectsListsWithoutTagsAndNonStringValues(): void
    {
        self::assertFalse($this->validate($this->propertyValidationAttribute, ' , , '));
        self::assertFalse($this->validate($this->propertyValidationAttribute, ['tag']));
        self::assertFalse($this->validate($this->propertyValidationAttribute, "\u{00A0}"));
    }

    public function testValidateRejectsEveryMalformedEntry(): void
    {
        self::assertFalse($this->validate($this->propertyValidationAttribute, 'valid, ' . str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)));
        self::assertFalse($this->validate($this->propertyValidationAttribute, str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1) . ', valid'));
        self::assertFalse($this->validate($this->propertyValidationAttribute, "valid, \xC3\x28"));
    }

    public function testGetErrorMessageDescribesTheRule(): void
    {
        self::assertSame(
            'Tag list must contain at least one tag and every tag must be a valid tag name.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }
}

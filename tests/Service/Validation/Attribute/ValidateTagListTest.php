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
        self::assertTrue($this->validate($this->propertyValidationAttribute, 'ratings, id-card'));
    }

    public function testRejectsReservedMetaTagNamesUnlessAllowedForSearchFilters(): void
    {
        $reservedList = 'rating, image';
        self::assertFalse($this->validate($this->propertyValidationAttribute, $reservedList));
        self::assertFalse($this->validate($this->propertyValidationAttribute, 'tag, HEIGHT'));

        $filterAttribute = new ValidateTagList(allowReserved: true);
        self::assertTrue($this->validate($filterAttribute, 'rating'));
        self::assertTrue($this->validate($filterAttribute, 'rating: safe, -id: >100, date: > 2026-01-01'));
        self::assertTrue($this->validate($filterAttribute, 'unknown: nonsense'));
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

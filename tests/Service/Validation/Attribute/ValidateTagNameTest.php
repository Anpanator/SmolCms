<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Service\Validation\Attribute\ValidateCategoryName;
use SmolCms\Service\Validation\Attribute\ValidateTagName;

class ValidateTagNameTest extends PropertyValidationAttributeTestCase
{
    private ValidateTagName $tagName;

    private ValidateCategoryName $categoryName;

    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateTagName();
        $this->tagName = new ValidateTagName();
        $this->categoryName = new ValidateCategoryName();
    }

    public function testAcceptsNamesTheServiceWillStore(): void
    {
        self::assertTrue($this->validate($this->tagName, 'tag'));
        self::assertTrue($this->validate($this->tagName, "  Tag   with\tSpaces  "));
        self::assertTrue($this->validate($this->tagName, str_repeat('x', TagInputLimits::MAX_TAG_LENGTH)));
        self::assertTrue($this->validate($this->tagName, 'ÄTAG'));
        self::assertTrue($this->validate($this->tagName, '😀'));
        self::assertTrue($this->validate($this->tagName, 'ratings'));
    }

    public function testRejectsReservedMetaTagNamesUnlessAllowedForCleanup(): void
    {
        foreach (['rating', ' Rating ', 'ID', 'date', 'orientation', 'width', 'height'] as $reserved) {
            self::assertFalse($this->validate($this->tagName, $reserved), $reserved);
            self::assertTrue(
                $this->validate(new ValidateTagName(allowReserved: true), $reserved),
                $reserved,
            );
        }
    }

    public function testRejectsNamesTheServiceWouldThrowFor(): void
    {
        self::assertFalse($this->validate($this->tagName, ''));
        self::assertFalse($this->validate($this->tagName, '   '));
        self::assertFalse($this->validate($this->tagName, 'contains,comma'));
        self::assertFalse($this->validate($this->tagName, str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)));
        self::assertFalse($this->validate($this->tagName, ['tag']));
        self::assertFalse($this->validate($this->tagName, 42));
        self::assertFalse($this->validate($this->tagName, "\xC3\x28"), 'invalid UTF-8');
    }

    public function testTagNamesAreMeasuredAfterCaseFolding(): void
    {
        // Full case folding turns every sharp s into "ss", so 100 of them exceed the limit.
        $sharpS = str_repeat('ß', TagInputLimits::MAX_TAG_LENGTH);
        self::assertFalse($this->validate($this->tagName, $sharpS));
        self::assertTrue($this->validate($this->tagName, str_repeat('ß', TagInputLimits::MAX_TAG_LENGTH / 2)));
    }

    public function testCategoryNamesKeepTheirCaseAndAreNotFolded(): void
    {
        self::assertTrue($this->validate($this->categoryName, ' Artist '));
        self::assertTrue($this->validate($this->categoryName, str_repeat('ß', TagInputLimits::MAX_TAG_LENGTH)));
        self::assertFalse($this->validate($this->categoryName, 'Artist, General'));
        self::assertFalse($this->validate($this->categoryName, ' '));
    }

    public function testErrorMessagesDescribeTheRule(): void
    {
        self::assertSame('Value must be a tag name of 1–100 characters without commas.', $this->tagName->getErrorMessage());
        self::assertSame('Value must be a category name of 1–100 characters without commas.', $this->categoryName->getErrorMessage());
    }
}

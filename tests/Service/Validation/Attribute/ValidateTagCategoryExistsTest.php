<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use PHPUnit\Framework\MockObject\MockObject;
use stdClass;
use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Service\Core\ServiceResolver;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Validation\Attribute\ValidateTagCategoryExists;
use SmolCms\Service\Validation\ValidationContext;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class ValidateTagCategoryExistsTest extends SimpleTestCase
{
    #[Mock(ServiceResolver::class)]
    private ServiceResolver|MockObject $serviceResolver;

    #[Mock(TagService::class)]
    private TagService|MockObject $tagService;

    private ValidateTagCategoryExists $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attribute = new ValidateTagCategoryExists();
    }

    public function testNullAndMalformedValuesNeverResolveAService(): void
    {
        $this->serviceResolver
            ->expects(self::never())
            ->method('getService');
        $this->tagService
            ->expects(self::never())
            ->method('categoryExists');

        self::assertTrue($this->validate(null), 'null selects the default category');
        self::assertFalse($this->validate(''));
        self::assertFalse($this->validate('has,comma'));
        self::assertFalse($this->validate(str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)));
        self::assertFalse($this->validate(['Artist']));
    }

    public function testResolvesTagServiceFromTheContextAndDelegatesTheLookup(): void
    {
        $this->expectLookup('aRtIsT', true);

        self::assertTrue($this->validate('aRtIsT'));
    }

    public function testUnknownCategoryFails(): void
    {
        $this->expectLookup('Missing category', false);

        self::assertFalse($this->validate('Missing category'));
    }

    public function testErrorMessageNamesTheRule(): void
    {
        $this->serviceResolver
            ->expects(self::never())
            ->method('getService');
        $this->tagService
            ->expects(self::never())
            ->method('categoryExists');

        self::assertSame('Value must be the name of an existing tag category.', $this->attribute->getErrorMessage());
    }

    private function expectLookup(string $name, bool $exists): void
    {
        $this->serviceResolver
            ->expects(self::once())
            ->method('getService')
            ->with(TagService::class)
            ->willReturn($this->tagService);
        $this->tagService
            ->expects(self::once())
            ->method('categoryExists')
            ->with($name)
            ->willReturn($exists);
    }

    private function validate(mixed $value): bool
    {
        return $this->attribute->validate($value, new ValidationContext(new stdClass(), $this->serviceResolver));
    }
}

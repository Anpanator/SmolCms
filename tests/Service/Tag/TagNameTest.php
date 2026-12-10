<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Tag;

use InvalidArgumentException;
use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Service\Tag\TagName;
use SmolCms\TestUtils\SimpleTestCase;

class TagNameTest extends SimpleTestCase
{
    public function testNormalizeCollapsesWhitespaceAndFoldsCase(): void
    {
        self::assertSame('multi word tag', TagName::normalize("  multi\tword\n tag  "));
        self::assertSame('ätag', TagName::normalize(' ÄTAG '));
        self::assertSame('strasse', TagName::normalize('Straße'));
    }

    public function testNormalizeCategoryCollapsesWhitespaceAndKeepsCase(): void
    {
        self::assertSame('Zzz Category', TagName::normalizeCategory(" Zzz   Category "));
    }

    public function testNormalizationRejectsInvalidUtf8(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TagName::normalize("\xC3\x28");
    }

    public function testIsValidMirrorsTheServiceRule(): void
    {
        self::assertTrue(TagName::isValid('  Tag   with\tSpaces  '));
        self::assertTrue(TagName::isValid(str_repeat('x', TagInputLimits::MAX_TAG_LENGTH)));
        self::assertTrue(TagName::isValidCategory('Artist'));

        foreach (['', '  ', 'not,a,tag', str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1), "\xC3\x28"] as $invalidName) {
            self::assertFalse(TagName::isValid($invalidName), "Expected '$invalidName' to be invalid.");
            self::assertFalse(TagName::isValidCategory($invalidName), "Expected '$invalidName' to be invalid.");
        }
    }

    public function testSatisfiesRuleChecksLengthAndCommasOfTheGivenName(): void
    {
        self::assertTrue(TagName::satisfiesRule('tag'));
        self::assertTrue(TagName::satisfiesRule(str_repeat('x', TagInputLimits::MAX_TAG_LENGTH)));
        self::assertFalse(TagName::satisfiesRule(''));
        self::assertFalse(TagName::satisfiesRule('tag,'));
        self::assertFalse(TagName::satisfiesRule(str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)));
    }

    public function testAssertValidThrowsForViolations(): void
    {
        TagName::assertValid('tag');
        $this->expectException(InvalidArgumentException::class);
        TagName::assertValid('tag,');
    }

    public function testSplitTrimsAndDropsEmptyEntries(): void
    {
        self::assertSame(['nature', 'multi word', 'sky'], TagName::split(' nature , , multi word,sky, '));
        self::assertSame([], TagName::split(' , , '));
        self::assertSame([], TagName::split(''));
    }

    public function testSplitUniqueKeepsTheFirstSpellingOfEachName(): void
    {
        self::assertSame(
            ['Nature', 'sky', 'ätag'],
            TagName::splitUnique('Nature, nature, NATURE, sky, ätag, ÄTAG'),
        );
        self::assertSame([], TagName::splitUnique(' , '));
    }
}

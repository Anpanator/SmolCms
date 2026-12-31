<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Constant;

use SmolCms\Data\Constant\MetaTag;
use SmolCms\TestUtils\SimpleTestCase;

final class MetaTagTest extends SimpleTestCase
{
    public function testNamesMatchTheReservedMetaTagSet(): void
    {
        self::assertSame(
            ['rating', 'id', 'date', 'orientation', 'width', 'height'],
            MetaTag::names(),
        );
    }

    public function testFromNameIsCaseFoldedAndTrimmed(): void
    {
        self::assertSame(MetaTag::RATING, MetaTag::fromName('  RaTiNg  '));
        self::assertSame(MetaTag::HEIGHT, MetaTag::fromName('HEIGHT'));
        self::assertSame(MetaTag::RATING, MetaTag::fromName('rating '));
        self::assertNull(MetaTag::fromName('rating extra'));
        self::assertNull(MetaTag::fromName('tags'));
    }

    public function testMatchingNamesFindSubstringsAnywhereInDeterministicOrder(): void
    {
        self::assertSame([], MetaTag::matchingNames(''));
        self::assertSame([], MetaTag::matchingNames('   '));
        self::assertSame(['date', 'orientation', 'rating'], MetaTag::matchingNames('A'));
        self::assertSame(['height', 'width'], MetaTag::matchingNames('H'));
        self::assertSame(['width'], MetaTag::matchingNames('TH'));
        self::assertSame(['id', 'width'], MetaTag::matchingNames('id'));
        self::assertSame(['rating'], MetaTag::matchingNames('TiNG'));
    }

    public function testComparisonSupportMatchesTheFilterContract(): void
    {
        self::assertTrue(MetaTag::ID->supportsComparison());
        self::assertTrue(MetaTag::DATE->supportsComparison());
        self::assertTrue(MetaTag::WIDTH->supportsComparison());
        self::assertTrue(MetaTag::HEIGHT->supportsComparison());
        self::assertFalse(MetaTag::RATING->supportsComparison());
        self::assertFalse(MetaTag::ORIENTATION->supportsComparison());
    }
}

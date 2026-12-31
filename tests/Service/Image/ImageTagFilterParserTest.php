<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use SmolCms\Data\Constant\ImageOrientation;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\MetaTag;
use SmolCms\Data\Constant\MetaTagComparison;
use SmolCms\Service\Image\ImageTagFilterParser;
use SmolCms\Service\Image\MetaTagCondition;
use SmolCms\TestUtils\SimpleTestCase;

final class ImageTagFilterParserTest extends SimpleTestCase
{
    private ImageTagFilterParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new ImageTagFilterParser();
    }

    public function testEmptyExpressionsProduceAnEmptyFilter(): void
    {
        foreach ([null, '', ' , '] as $expression) {
            $filter = $this->parser->parse($expression);
            self::assertFalse($filter->matchesNothing());
            self::assertTrue($filter->isEmpty());
            self::assertSame([], $filter->tags);
            self::assertSame([], $filter->excludedTags);
            self::assertSame([], $filter->metaTagConditions);
        }
    }

    public function testRegularTagsAreTrimmedCaseFoldedDeduplicatedAndNegatable(): void
    {
        $filter = $this->parser->parse('  Alpha , beta, ALPHA, -Gamma , - gamma ,, ');

        self::assertFalse($filter->matchesNothing());
        self::assertSame(['alpha', 'beta'], $filter->tags);
        self::assertSame(['gamma'], $filter->excludedTags);
        self::assertSame([], $filter->metaTagConditions);
        self::assertFalse($filter->isEmpty());
    }

    public function testEveryMetaTagMapsToTypedConditionsAndModifiers(): void
    {
        $filter = $this->parser->parse(
            'rating: safe, ID: > 100, date: < 2026-02-01, orientation: Portrait, '
            . 'width: 80, height: > 50, -rating: hardcore',
        );

        self::assertFalse($filter->matchesNothing());
        self::assertSame([], $filter->tags);
        self::assertSame([], $filter->excludedTags);
        self::assertEquals(
            [
                new MetaTagCondition(MetaTag::RATING, MetaTagComparison::EQUALS, false, ImageRating::SAFE),
                new MetaTagCondition(MetaTag::ID, MetaTagComparison::GREATER_THAN, false, 100),
                new MetaTagCondition(MetaTag::DATE, MetaTagComparison::LESS_THAN, false, '2026-02-01'),
                new MetaTagCondition(MetaTag::ORIENTATION, MetaTagComparison::EQUALS, false, ImageOrientation::PORTRAIT),
                new MetaTagCondition(MetaTag::WIDTH, MetaTagComparison::EQUALS, false, 80),
                new MetaTagCondition(MetaTag::HEIGHT, MetaTagComparison::GREATER_THAN, false, 50),
                new MetaTagCondition(MetaTag::RATING, MetaTagComparison::EQUALS, true, ImageRating::HARDCORE),
            ],
            $filter->metaTagConditions,
        );
    }

    public function testMetaNamesValuesAndWhitespaceAreNormalized(): void
    {
        $filter = $this->parser->parse(
            '  RATING :   SAFE  , date:>   2026-01-01, id:  0010  , orientation: LANDSCAPE, '
            . 'width: 000, height: 010  ',
        );

        self::assertFalse($filter->matchesNothing());
        self::assertEquals(
            [
                new MetaTagCondition(MetaTag::RATING, MetaTagComparison::EQUALS, false, ImageRating::SAFE),
                new MetaTagCondition(MetaTag::DATE, MetaTagComparison::GREATER_THAN, false, '2026-01-01'),
                new MetaTagCondition(MetaTag::ID, MetaTagComparison::EQUALS, false, 10),
                new MetaTagCondition(MetaTag::ORIENTATION, MetaTagComparison::EQUALS, false, ImageOrientation::LANDSCAPE),
                new MetaTagCondition(MetaTag::WIDTH, MetaTagComparison::EQUALS, false, 0),
                new MetaTagCondition(MetaTag::HEIGHT, MetaTagComparison::EQUALS, false, 10),
            ],
            $filter->metaTagConditions,
        );
    }

    public function testMetaConditionKeepsWhitespaceAfterColonAndModifierForComparisonValues(): void
    {
        $filter = $this->parser->parse('date:   >    2026-01-01');
        self::assertEquals(
            [new MetaTagCondition(MetaTag::DATE, MetaTagComparison::GREATER_THAN, false, '2026-01-01')],
            $filter->metaTagConditions,
        );

        $lessThan = $this->parser->parse('-date:   <   2026-02-01');
        self::assertEquals(
            [new MetaTagCondition(MetaTag::DATE, MetaTagComparison::LESS_THAN, true, '2026-02-01')],
            $lessThan->metaTagConditions,
        );
    }

    public function testNonsensicalFiltersMakeTheWholeFilterMatchNothing(): void
    {
        $invalidExpressions = [
            'unknown meta name' => 'unknown: value',
            'missing meta name' => ': value',
            'unknown meta after negation' => '-unknown: value',
            'missing rating value' => 'rating:',
            'rating with spaces only' => 'rating:   ',
            'unknown rating' => 'rating: explicit',
            'rating comparison' => 'rating: <safe',
            'rating non-equality comparison' => 'rating: >safe',
            'orientation comparison' => 'orientation: >landscape',
            'unknown orientation' => 'orientation: square',
            'id zero' => 'id: 0',
            'id negative' => 'id: -1',
            'id text' => 'id: abc',
            'id float' => 'id: 1.5',
            'id overflow' => 'id: ' . PHP_INT_MAX . '0',
            'date invalid calendar day' => 'date: 2026-02-30',
            'date missing zero padding' => 'date: 2026-1-1',
            'date with time' => 'date: 2026-01-01 12:00:00',
            'date comparison missing value' => 'date: >',
            'date modifier with equals' => 'date: >=2026-01-01',
            'width negative' => 'width: -5',
            'width text' => 'width: wide',
            'height overflow' => 'height: ' . PHP_INT_MAX . '0',
            'height modifier missing value' => 'height: <   ',
            'dash only' => '-',
            'dash whitespace only' => '-   ',
            'overlong tag' => str_repeat('x', 101),
            'invalid UTF-8' => "\xFF",
            'valid then invalid' => 'valid, rating: bogus',
            'unknown colon tag' => 'foo:bar',
            'duplicate colon' => 'date: 2026-01-01:extra',
        ];

        foreach ($invalidExpressions as $label => $expression) {
            $filter = $this->parser->parse($expression);
            self::assertTrue($filter->matchesNothing(), $label);
            self::assertSame([], $filter->tags, $label);
            self::assertSame([], $filter->excludedTags, $label);
            self::assertSame([], $filter->metaTagConditions, $label);
        }
    }

    public function testValidBoundaryValuesAreAccepted(): void
    {
        $maxId = $this->parser->parse('id: ' . PHP_INT_MAX);
        self::assertFalse($maxId->matchesNothing());
        self::assertSame(PHP_INT_MAX, $maxId->metaTagConditions[0]->value);

        $leapDay = $this->parser->parse('date: 2024-02-29');
        self::assertFalse($leapDay->matchesNothing());
        self::assertSame('2024-02-29', $leapDay->metaTagConditions[0]->value);

        $zeroId = $this->parser->parse('id: 000');
        self::assertTrue($zeroId->matchesNothing(), 'ID zero is not positive even with leading zeros.');
    }

    public function testWithTagsMergesAndDeduplicatesNormalizedRegularTags(): void
    {
        $filter = $this->parser->parse('alpha')->withTags(['beta', 'alpha', 'gamma']);

        self::assertSame(['alpha', 'beta', 'gamma'], $filter->tags);
        self::assertEquals($filter, $filter->withTags([]));
    }
}

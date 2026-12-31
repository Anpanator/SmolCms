<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\ImageOrientation;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\MetaTag;
use SmolCms\Data\Constant\MetaTagComparison;
use SmolCms\Service\Tag\TagName;

/**
 * Parses the comma-separated image-list tag search into regular tag filters and
 * meta-tag predicates. Invalid or unknown terms make the whole filter match no
 * images instead of failing the request.
 */
final readonly class ImageTagFilterParser
{
    private const string DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';

    public function parse(?string $expression): ImageTagFilter
    {
        if ($expression === null) {
            return ImageTagFilter::empty();
        }

        $tags = [];
        $excludedTags = [];
        $metaTagConditions = [];
        foreach (TagName::split($expression) as $segment) {
            if (!mb_check_encoding($segment, 'UTF-8')) {
                return ImageTagFilter::matchingNothing();
            }
            $negated = str_starts_with($segment, '-');
            if ($negated) {
                $segment = trim(substr($segment, 1));
            }
            if ($segment === '') {
                return ImageTagFilter::matchingNothing();
            }

            $colonIndex = strpos($segment, ':');
            if ($colonIndex === false) {
                $tagName = $this->normalizeRegularTag($segment);
                if ($tagName === null) {
                    return ImageTagFilter::matchingNothing();
                }
                if ($negated) {
                    $excludedTags[$tagName] = $tagName;
                } else {
                    $tags[$tagName] = $tagName;
                }
                continue;
            }

            $metaTag = MetaTag::fromName(substr($segment, 0, $colonIndex));
            if ($metaTag === null) {
                return ImageTagFilter::matchingNothing();
            }
            $condition = $this->parseMetaCondition(
                $metaTag,
                substr($segment, $colonIndex + 1),
                $negated,
            );
            if ($condition === null) {
                return ImageTagFilter::matchingNothing();
            }
            $metaTagConditions[] = $condition;
        }

        return ImageTagFilter::fromParts(
            array_values($tags),
            array_values($excludedTags),
            $metaTagConditions,
        );
    }

    private function normalizeRegularTag(string $segment): ?string
    {
        try {
            $tagName = TagName::normalize($segment);
        } catch (InvalidArgumentException) {
            return null;
        }
        return TagName::satisfiesRule($tagName) ? $tagName : null;
    }

    private function parseMetaCondition(
        MetaTag $metaTag,
        string $rawValue,
        bool $negated,
    ): ?MetaTagCondition
    {
        $value = trim($rawValue);
        if ($value === '') {
            return null;
        }

        $comparison = MetaTagComparison::EQUALS;
        $modifierComparison = MetaTagComparison::fromModifier(substr($value, 0, 1));
        if ($modifierComparison !== null) {
            if (!$metaTag->supportsComparison()) {
                return null;
            }
            $comparison = $modifierComparison;
            $value = trim(substr($value, 1));
            if ($value === '') {
                return null;
            }
        }

        $parsedValue = $this->parseMetaValue($metaTag, $value);
        if ($parsedValue === null) {
            return null;
        }
        return new MetaTagCondition($metaTag, $comparison, $negated, $parsedValue);
    }

    private function parseMetaValue(
        MetaTag $metaTag,
        string $value,
    ): ImageRating|ImageOrientation|int|string|null {
        return match ($metaTag) {
            MetaTag::RATING => ImageRating::tryFrom(mb_convert_case($value, MB_CASE_FOLD, 'UTF-8')),
            MetaTag::ORIENTATION => ImageOrientation::tryFrom(mb_convert_case($value, MB_CASE_FOLD, 'UTF-8')),
            MetaTag::ID => self::parseInteger($value, positive: true),
            MetaTag::WIDTH, MetaTag::HEIGHT => self::parseInteger($value, positive: false),
            MetaTag::DATE => self::parseDate($value),
        };
    }

    private static function parseInteger(string $value, bool $positive): ?int
    {
        if ($value === '' || !ctype_digit($value)) {
            return null;
        }
        $digits = ltrim($value, '0');
        if ($digits === '') {
            return $positive ? null : 0;
        }
        $maximum = (string)PHP_INT_MAX;
        if (strlen($digits) > strlen($maximum)
            || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            return null;
        }
        $number = (int)$digits;
        if ($positive && $number < 1) {
            return null;
        }
        return $number;
    }

    private static function parseDate(string $value): ?string
    {
        if (preg_match(self::DATE_PATTERN, $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat(
            '!' . DateTimeFormat::DATE,
            $value,
            new DateTimeZone('UTC'),
        );
        if ($date === false || $date->format(DateTimeFormat::DATE) !== $value) {
            return null;
        }
        return $value;
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\Tag;

use InvalidArgumentException;
use SmolCms\Data\Constant\MetaTag;
use SmolCms\Data\Constant\TagInputLimits;

/**
 * The single definition of a well-formed tag or category name. Tag services
 * and the validation attributes on request classes both delegate here, so a
 * request that passes validation is guaranteed to be accepted by the services.
 */
final class TagName
{
    private const string NAME_RULE_MESSAGE = 'Name must be 1–100 characters and must not contain a comma.';
    private const string RESERVED_NAME_MESSAGE = 'Name is reserved for an image search meta tag.';
    private const string UTF8_MESSAGE = 'Name must be valid UTF-8.';

    private function __construct()
    {
    }

    /**
     * Applies Unicode full case folding and normalizes whitespace, without validation.
     *
     * @throws InvalidArgumentException When the name is not valid UTF-8.
     */
    public static function normalize(string $name): string
    {
        return mb_convert_case(self::collapseWhitespace($name) ?? throw new InvalidArgumentException(self::UTF8_MESSAGE), MB_CASE_FOLD, 'UTF-8');
    }

    /**
     * Normalizes and validates a tag name for writes and lookups.
     *
     * @throws InvalidArgumentException When the name is not valid UTF-8 or violates the name rule.
     */
    public static function normalizeTag(string $name): string
    {
        $normalized = self::normalize($name);
        self::assertValid($normalized);
        return $normalized;
    }

    /**
     * Normalizes and validates a tag name for creating or associating tags.
     *
     * @throws InvalidArgumentException When the name is malformed or reserved for a meta tag.
     */
    public static function normalizeWritableTag(string $name): string
    {
        $normalized = self::normalizeTag($name);
        if (MetaTag::tryFrom($normalized) !== null) {
            throw new InvalidArgumentException(self::RESERVED_NAME_MESSAGE);
        }
        return $normalized;
    }

    /**
     * Normalizes whitespace only: category names keep their case.
     *
     * @throws InvalidArgumentException When the name is not valid UTF-8.
     */
    public static function normalizeCategory(string $name): string
    {
        return self::collapseWhitespace($name) ?? throw new InvalidArgumentException(self::UTF8_MESSAGE);
    }

    /**
     * Normalizes and validates a category name for writes and lookups.
     *
     * @throws InvalidArgumentException When the name is not valid UTF-8 or violates the name rule.
     */
    public static function normalizeCategoryName(string $name): string
    {
        $normalized = self::normalizeCategory($name);
        self::assertValid($normalized);
        return $normalized;
    }

    /**
     * Splits a comma-separated tag list, trimming entries and dropping empty
     * ones. The original spelling is preserved; services normalize later.
     *
     * @return list<string>
     */
    public static function split(string $names): array
    {
        $result = [];
        foreach (explode(',', $names) as $name) {
            $name = trim($name);
            if ($name !== '') {
                $result[] = $name;
            }
        }
        return $result;
    }

    /**
     * Splits a tag list and keeps the first spelling of each case-insensitively
     * equal name.
     *
     * @return list<string>
     */
    public static function splitUnique(string $names): array
    {
        $result = [];
        foreach (self::split($names) as $name) {
            $key = mb_strtolower($name, 'UTF-8');
            $result[$key] ??= $name;
        }
        return array_values($result);
    }

    /**
     * Whether the value is a well-formed tag name once normalized.
     */
    public static function isValid(string $name): bool
    {
        $collapsed = self::collapseWhitespace($name);
        return $collapsed !== null
            && self::satisfiesRule(mb_convert_case($collapsed, MB_CASE_FOLD, 'UTF-8'));
    }

    /**
     * Whether the value is a well-formed tag name that is not reserved for a meta tag.
     */
    public static function isValidWritable(string $name): bool
    {
        $collapsed = self::collapseWhitespace($name);
        if ($collapsed === null) {
            return false;
        }
        $normalized = mb_convert_case($collapsed, MB_CASE_FOLD, 'UTF-8');
        return self::satisfiesRule($normalized) && MetaTag::tryFrom($normalized) === null;
    }

    /**
     * Whether the name matches a reserved meta-tag name case-insensitively.
     */
    public static function isReserved(string $name): bool
    {
        $collapsed = self::collapseWhitespace($name);
        if ($collapsed === null) {
            return false;
        }
        return MetaTag::tryFrom(mb_convert_case($collapsed, MB_CASE_FOLD, 'UTF-8')) !== null;
    }

    /**
     * Whether the value is a well-formed category name once normalized.
     */
    public static function isValidCategory(string $name): bool
    {
        $collapsed = self::collapseWhitespace($name);
        return $collapsed !== null && self::satisfiesRule($collapsed);
    }

    /**
     * The length and character rule applied to an already normalized name.
     */
    public static function satisfiesRule(string $normalizedName): bool
    {
        $length = mb_strlen($normalizedName, 'UTF-8');
        return $length >= 1
            && $length <= TagInputLimits::MAX_TAG_LENGTH
            && !str_contains($normalizedName, ',');
    }

    /**
     * @throws InvalidArgumentException When the normalized name violates the rule.
     */
    public static function assertValid(string $normalizedName): void
    {
        if (!self::satisfiesRule($normalizedName)) {
            throw new InvalidArgumentException(self::NAME_RULE_MESSAGE);
        }
    }

    /** @return string|null Null when the name is not valid UTF-8. */
    private static function collapseWhitespace(string $name): ?string
    {
        $collapsed = preg_replace('/[\s\p{Z}]+/u', ' ', $name);
        return $collapsed === null ? null : trim($collapsed);
    }
}

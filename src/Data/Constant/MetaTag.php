<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

/**
 * Reserved meta-tag names for image search filters. These names cannot be used
 * for regular tags; they are shared by the filter parser, autocomplete, and
 * write validation.
 */
enum MetaTag: string
{
    case RATING = 'rating';
    case ID = 'id';
    case DATE = 'date';
    case ORIENTATION = 'orientation';
    case WIDTH = 'width';
    case HEIGHT = 'height';

    public function supportsComparison(): bool
    {
        return match ($this) {
            self::ID, self::DATE, self::WIDTH, self::HEIGHT => true,
            self::RATING, self::ORIENTATION => false,
        };
    }

    public static function fromName(string $name): ?self
    {
        $normalized = mb_convert_case(trim($name), MB_CASE_FOLD, 'UTF-8');
        return self::tryFrom($normalized);
    }

    /** @return list<string> */
    public static function names(): array
    {
        $names = [];
        foreach (self::cases() as $metaTag) {
            $names[] = $metaTag->value;
        }
        return $names;
    }

    /** @return list<string> */
    public static function matchingNames(string $query): array
    {
        $normalizedQuery = mb_convert_case(trim($query), MB_CASE_FOLD, 'UTF-8');
        if ($normalizedQuery === '') {
            return [];
        }

        $matches = [];
        foreach (self::cases() as $metaTag) {
            if (str_contains($metaTag->value, $normalizedQuery)) {
                $matches[] = $metaTag->value;
            }
        }
        sort($matches, SORT_STRING);
        return $matches;
    }
}

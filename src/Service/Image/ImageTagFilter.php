<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

/**
 * Parsed image-list tag filter. Every term is combined with AND; meta predicates
 * and excluded regular tags use logical negation, including nullable rows.
 */
final readonly class ImageTagFilter
{
    /**
     * @param list<string> $tags Normalized regular tag names that must all be present.
     * @param list<string> $excludedTags Normalized regular tag names that must all be absent.
     * @param list<MetaTagCondition> $metaTagConditions Parsed meta-tag predicates.
     */
    private function __construct(
        public array $tags,
        public array $excludedTags,
        public array $metaTagConditions,
        private bool $matchesNothing,
    ) {
    }

    public static function empty(): self
    {
        return new self([], [], [], false);
    }

    public static function matchingNothing(): self
    {
        return new self([], [], [], true);
    }

    /**
     * @param list<string> $tags
     * @param list<string> $excludedTags
     * @param list<MetaTagCondition> $metaTagConditions
     */
    public static function fromParts(
        array $tags,
        array $excludedTags,
        array $metaTagConditions,
        bool $matchesNothing = false,
    ): self {
        if ($matchesNothing) {
            return self::matchingNothing();
        }
        return new self(
            $tags |> array_unique(...) |> array_values(...),
            $excludedTags |> array_unique(...) |> array_values(...),
            $metaTagConditions |> array_values(...),
            false,
        );
    }

    public function matchesNothing(): bool
    {
        return $this->matchesNothing;
    }

    public function isEmpty(): bool
    {
        return !$this->matchesNothing
            && $this->tags === []
            && $this->excludedTags === []
            && $this->metaTagConditions === [];
    }

    /** @param list<string> $additionalTags */
    public function withTags(array $additionalTags): self
    {
        if ($this->matchesNothing) {
            return $this;
        }
        return self::fromParts(
            [...$this->tags, ...$additionalTags],
            $this->excludedTags,
            $this->metaTagConditions,
        );
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use SmolCms\Data\Constant\ImageOrientation;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\MetaTag;
use SmolCms\Data\Constant\MetaTagComparison;

/**
 * One parsed meta-tag predicate. Date values are canonical YYYY-MM-DD strings;
 * rating and orientation values are their enums; numeric meta tags are ints.
 */
final readonly class MetaTagCondition
{
    public function __construct(
        public MetaTag $metaTag,
        public MetaTagComparison $comparison,
        public bool $negated,
        public ImageRating|ImageOrientation|int|string $value,
    ) {
    }
}

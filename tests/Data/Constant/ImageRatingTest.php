<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Constant;

use SmolCms\Data\Constant\ImageRating;
use SmolCms\TestUtils\SimpleTestCase;

class ImageRatingTest extends SimpleTestCase
{
    public function testCasesExposeTheSupportedRatingValues(): void
    {
        $values = [];
        foreach (ImageRating::cases() as $rating) {
            $values[] = $rating->value;
        }
        self::assertSame(['safe', 'questionable', 'nudity', 'hardcore'], $values);
        foreach ($values as $value) {
            self::assertSame($value, ImageRating::from($value)->value);
        }
        self::assertNull(ImageRating::tryFrom('explicit'));
        self::assertNull(ImageRating::tryFrom(''));
    }
}

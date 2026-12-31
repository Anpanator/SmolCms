<?php
declare(strict_types=1);

namespace SmolCms\Data\Constant;

/**
 * Content rating of an uploaded image. Null means the image is unrated.
 *
 * Matches the CHECK constraint on the `image` table in private/init/init_sqlite.sql.
 */
enum ImageRating: string
{
    case SAFE = 'safe';
    case QUESTIONABLE = 'questionable';
    case NUDITY = 'nudity';
    case HARDCORE = 'hardcore';
}

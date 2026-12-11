<?php
declare(strict_types=1);

namespace SmolCms\Data\Upload;

/**
 * Expected batch-upload rejection reasons. The HTTP controller maps them to
 * status codes; direct callers can branch on them without parsing messages.
 */
enum ImageUploadFailure
{
    case INVALID_FILE;
    case DUPLICATE;
    case TOO_LARGE;
    case UNREADABLE;
}

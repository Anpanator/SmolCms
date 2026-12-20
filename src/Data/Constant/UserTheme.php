<?php
declare(strict_types=1);

namespace SmolCms\Data\Constant;

/** Per-user color themes stored in `user.theme` and exposed by the session API. */
enum UserTheme: string
{
    case LIGHT = 'light';
    case DARK = 'dark';
}

<?php
declare(strict_types=1);

namespace SmolCms\Data\Constant;

enum ProjectStateKind: string
{
    case TODO = 'todo';
    case WIP = 'wip';
    case DONE = 'done';
    case REJECTED = 'rejected';
    case CUSTOM = 'custom';

    public function isMandatory(): bool
    {
        return $this !== self::CUSTOM;
    }

    public function isBoardPaginated(): bool
    {
        return $this === self::DONE || $this === self::REJECTED;
    }
}

<?php
declare(strict_types=1);

namespace SmolCms\Data\Constant;

enum TaskCommentDecisionType: string
{
    case SIMPLE = 'simple';
    case OPTIONS = 'options';
}

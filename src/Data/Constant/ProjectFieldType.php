<?php
declare(strict_types=1);

namespace SmolCms\Data\Constant;

enum ProjectFieldType: string
{
    case TEXT = 'text';
    case NUMBER = 'number';
    case DATE = 'date';
    case SELECT = 'select';
    case CHECKBOX = 'checkbox';
}

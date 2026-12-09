<?php
declare(strict_types=1);

namespace SmolCms\Data\Constant;

/**
 * Creation-time and resolution limits for decision comments. The API rules,
 * browser validation, and the generated validation contract share these
 * values.
 */
final class TaskCommentDecisionLimits
{
    public const int MAX_OPTIONS = 20;
    public const int MAX_LABEL_LENGTH = 128;
    public const int MAX_TEXT_LENGTH = 128;
    public const int MAX_CUSTOM_TEXT_LENGTH = 128;

    public const string APPROVE_LABEL = 'Approve';
    public const string REJECT_LABEL = 'Reject';
    public const string CUSTOM_LABEL = 'Custom decision';
}

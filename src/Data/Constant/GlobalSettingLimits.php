<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

/**
 * Validation bounds shared by global setting services, request attributes,
 * and the generated browser validation contract.
 */
final class GlobalSettingLimits
{
    public const int AUDIT_LOG_RETENTION_MONTHS_MIN = 1;
    public const int AUDIT_LOG_RETENTION_MONTHS_MAX = 120;
    public const int RATE_LIMIT_COUNT_MIN = 1;
    public const int RATE_LIMIT_COUNT_MAX = 1000;
    public const int RATE_LIMIT_SECONDS_MIN = 1;
    public const int RATE_LIMIT_SECONDS_MAX = 604800;
}

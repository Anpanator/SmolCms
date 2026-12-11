<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

enum AuditActionType: int
{
    case TAG_ADDED = 1;
    case TAG_REMOVED = 2;
    case TAG_DELETED = 3;
    case IMAGE_DELETED = 4;
    case IMAGE_UPLOADED = 5;
    case IMAGE_RESTORED = 6;
    case IMAGE_QUEUED_FOR_DELETION = 7;
    case USER_STATE_CHANGED = 8;
    case LOGIN_SUCCEEDED = 9;
    case LOGIN_FAILED = 10;
    case LOGOUT = 11;
    case RATE_LIMITED = 12;
    case IMAGE_APPROVED = 13;
    case IMAGE_REJECTED = 14;
    case TAG_SUGGESTION_APPROVED = 15;
    case TAG_SUGGESTION_REJECTED = 16;
    case USER_ACCESS_LEVEL_CHANGED = 17;
    case USER_LOGIN_NAME_CHANGED = 18;
    case USER_DISPLAY_NAME_CHANGED = 19;
    case API_KEY_GENERATED = 20;
    case API_KEY_DELETED = 21;
    case USER_REGISTERED = 22;
    case IMAGE_DUPLICATE_DELETED = 23;
}

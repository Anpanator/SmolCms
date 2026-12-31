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
    case GLOBAL_SETTING_UPDATED = 24;
    case GLOBAL_SETTING_RESET = 25;
    case SHARE_LINK_CREATED = 26;
    case SHARE_LINK_DELETED = 27;
    case WEBAUTHN_CREDENTIAL_REGISTERED = 28;
    case WEBAUTHN_CREDENTIAL_REMOVED = 29;
    case WEBAUTHN_CREDENTIAL_RESET = 30;
    case USER_PASSWORD_CHANGED = 31;
    case IMAGE_RATING_CHANGED = 32;

    /** Human-readable label shown in the audit log; exported to public/js/auditActionLabels.js. */
    public function label(): string
    {
        return match ($this) {
            self::TAG_ADDED => 'Tag added',
            self::TAG_REMOVED => 'Tag removed',
            self::TAG_DELETED => 'Tag deleted',
            self::IMAGE_DELETED => 'Image deleted',
            self::IMAGE_UPLOADED => 'Image uploaded',
            self::IMAGE_RESTORED => 'Image restored',
            self::IMAGE_QUEUED_FOR_DELETION => 'Image queued for deletion',
            self::USER_STATE_CHANGED => 'User state changed',
            self::LOGIN_SUCCEEDED => 'Login succeeded',
            self::LOGIN_FAILED => 'Login failed',
            self::LOGOUT => 'Logout',
            self::RATE_LIMITED => 'Rate limited',
            self::IMAGE_APPROVED => 'Image approved',
            self::IMAGE_REJECTED => 'Image rejected',
            self::TAG_SUGGESTION_APPROVED => 'Tag suggestion approved',
            self::TAG_SUGGESTION_REJECTED => 'Tag suggestion rejected',
            self::USER_ACCESS_LEVEL_CHANGED => 'Access level changed',
            self::USER_LOGIN_NAME_CHANGED => 'Login name changed',
            self::USER_DISPLAY_NAME_CHANGED => 'Display name changed',
            self::API_KEY_GENERATED => 'API key generated',
            self::API_KEY_DELETED => 'API key deleted',
            self::USER_REGISTERED => 'User registered',
            self::IMAGE_DUPLICATE_DELETED => 'Duplicate image deleted',
            self::GLOBAL_SETTING_UPDATED => 'Global setting updated',
            self::GLOBAL_SETTING_RESET => 'Global setting reset',
            self::SHARE_LINK_CREATED => 'Share link created',
            self::SHARE_LINK_DELETED => 'Share link deleted',
            self::WEBAUTHN_CREDENTIAL_REGISTERED => 'WebAuthn credential registered',
            self::WEBAUTHN_CREDENTIAL_REMOVED => 'WebAuthn credential removed',
            self::WEBAUTHN_CREDENTIAL_RESET => 'WebAuthn credentials reset',
            self::USER_PASSWORD_CHANGED => 'Password changed',
            self::IMAGE_RATING_CHANGED => 'Image rating changed',
        };
    }
}

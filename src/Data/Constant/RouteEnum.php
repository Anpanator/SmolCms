<?php
declare(strict_types=1);

namespace SmolCms\Data\Constant;

/**
 * Single source of truth for server route keys and paths.
 *
 * This is deliberately a pure enum: PHP 8.5 forbids duplicate backed values,
 * while several routes share a path across HTTP methods. Use path() for the URL
 * and ->name for routing-configuration keys.
 */
enum RouteEnum
{
    case START_PAGE;
    case HEALTHZ;
    case LOGIN;
    case LOGIN_POST;
    case LOGOUT;
    case REGISTER;
    case REGISTER_POST;
    case SETTINGS;
    case SETTINGS_POST;
    case UPLOAD_IMAGE;
    case UPLOAD_IMAGE_POST;
    case UPLOAD_IMAGE_OPTIONS;
    case IMAGE_DISPLAY;
    case IMAGE_REVIEW;
    case TAGS_PAGE;
    case TAG_QUEUE;
    case DELETE_QUEUE;
    case TAGME_QUEUE;
    case USER_MANAGEMENT;
    case USER_PROFILE;
    case AUDIT_LOG;
    case API_SESSION;
    case API_SESSION_QUICK_TAGS;
    case API_IMAGES;
    case API_IMAGE_DETAIL;
    case API_IMAGE_NEIGHBOR;
    case API_TAGS;
    case API_TAGS_POST;
    case API_TAGS_QUICK;
    case API_TAG_SUGGEST;
    case API_TAG_CATEGORIES;
    case API_TAG_CATEGORIES_POST;
    case API_TAG_DELETE;
    case API_IMAGE_SAMPLE;
    case API_IMAGE_DOWNLOAD;
    case API_REVIEW_QUEUE;
    case API_REVIEW_APPROVE;
    case API_REVIEW_REJECT;
    case API_IMAGE_DELETE;
    case API_DELETE_QUEUE;
    case API_DELETE_QUEUE_DELETE;
    case API_DELETE_QUEUE_DELETE_ALL;
    case API_DELETE_QUEUE_RESTORE;
    case API_IMAGE_TAGS;
    case API_IMAGE_TAGS_REMOVE;
    case API_TAG_SUGGESTIONS;
    case API_TAG_SUGGESTION_QUEUE;
    case API_TAG_SUGGESTION_APPROVE;
    case API_TAG_SUGGESTION_REJECT;
    case API_AUDIT_LOG;
    case API_USERS;
    case API_USERS_UPDATE;
    case API_PROFILE;
    case API_PROFILE_API_KEY;
    case API_PROFILE_API_KEY_POST;
    case API_PROFILE_API_KEY_DELETE;
    case API_USER_PROFILE;
    case API_TAGME_RANDOM;

    public function path(): string
    {
        return match ($this) {
            self::START_PAGE => '/',
            self::HEALTHZ => '/healthz',
            self::LOGIN,
            self::LOGIN_POST => '/login',
            self::LOGOUT => '/logout',
            self::REGISTER,
            self::REGISTER_POST => '/register',
            self::SETTINGS,
            self::SETTINGS_POST => '/settings',
            self::UPLOAD_IMAGE,
            self::UPLOAD_IMAGE_POST,
            self::UPLOAD_IMAGE_OPTIONS => '/upload-image',
            self::IMAGE_DISPLAY => '/image',
            self::IMAGE_REVIEW => '/review',
            self::TAGS_PAGE => '/tags',
            self::TAG_QUEUE => '/tag-queue',
            self::DELETE_QUEUE => '/delete-queue',
            self::TAGME_QUEUE => '/tagme',
            self::USER_MANAGEMENT => '/users',
            self::USER_PROFILE => '/user',
            self::AUDIT_LOG => '/audit-log',
            self::API_SESSION => '/api/session',
            self::API_SESSION_QUICK_TAGS => '/api/session/quick-tags',
            self::API_IMAGES => '/api/images',
            self::API_IMAGE_DETAIL => '/api/image/detail',
            self::API_IMAGE_NEIGHBOR => '/api/image/neighbor',
            self::API_TAGS,
            self::API_TAGS_POST => '/api/tags',
            self::API_TAGS_QUICK => '/api/tags/quick',
            self::API_TAG_SUGGEST => '/api/tags/suggest',
            self::API_TAG_CATEGORIES,
            self::API_TAG_CATEGORIES_POST => '/api/tag-categories',
            self::API_TAG_DELETE => '/api/tags/delete',
            self::API_IMAGE_SAMPLE => '/api/image/sample',
            self::API_IMAGE_DOWNLOAD => '/api/image/download',
            self::API_REVIEW_QUEUE => '/api/review/queue',
            self::API_REVIEW_APPROVE => '/api/review/approve',
            self::API_REVIEW_REJECT => '/api/review/reject',
            self::API_IMAGE_DELETE => '/api/image/delete',
            self::API_DELETE_QUEUE => '/api/delete-queue',
            self::API_DELETE_QUEUE_DELETE => '/api/delete-queue/delete',
            self::API_DELETE_QUEUE_DELETE_ALL => '/api/delete-queue/delete-all',
            self::API_DELETE_QUEUE_RESTORE => '/api/delete-queue/restore',
            self::API_IMAGE_TAGS => '/api/image/tags',
            self::API_IMAGE_TAGS_REMOVE => '/api/image/tags/remove',
            self::API_TAG_SUGGESTIONS => '/api/tag-suggestions',
            self::API_TAG_SUGGESTION_QUEUE => '/api/tag-suggestions/queue',
            self::API_TAG_SUGGESTION_APPROVE => '/api/tag-suggestions/approve',
            self::API_TAG_SUGGESTION_REJECT => '/api/tag-suggestions/reject',
            self::API_AUDIT_LOG => '/api/audit-log',
            self::API_USERS => '/api/users',
            self::API_USERS_UPDATE => '/api/users/update',
            self::API_PROFILE => '/api/profile',
            self::API_PROFILE_API_KEY,
            self::API_PROFILE_API_KEY_POST,
            self::API_PROFILE_API_KEY_DELETE => '/api/profile/api-key',
            self::API_USER_PROFILE => '/api/user/profile',
            self::API_TAGME_RANDOM => '/api/tagme/random',
        };
    }
}

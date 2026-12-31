<?php
declare(strict_types=1);

namespace SmolCms\Data\Constant;

/**
 * Single source of truth for server route keys and paths.
 *
 * This is deliberately a pure enum: PHP forbids duplicate backed values,
 * while several routes share a path across HTTP methods. Use path() for the URL
 * and ->name for routing-configuration keys.
 */
enum RouteEnum
{
    case START_PAGE;
    case HEALTHZ;
    case CLIENT_IP;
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
    case GLOBAL_SETTINGS;
    case API_SESSION;
    case API_SESSION_QUICK_TAGS;
    case API_LOGIN_WEBAUTHN_OPTIONS;
    case API_LOGIN_WEBAUTHN;
    case API_REAUTH_OPTIONS;
    case API_REAUTH;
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
    case API_IMAGE_RATING;
    case API_TAG_SUGGESTIONS;
    case API_TAG_SUGGESTION_QUEUE;
    case API_TAG_SUGGESTION_APPROVE;
    case API_TAG_SUGGESTION_REJECT;
    case API_AUDIT_LOG;
    case API_GLOBAL_SETTINGS;
    case API_GLOBAL_SETTINGS_POST;
    case API_USERS;
    case API_USERS_UPDATE;
    case API_USERS_WEBAUTHN_RESET;
    case API_PROFILE;
    case API_PROFILE_THEME;
    case API_PROFILE_BLACKLISTED_TAGS;
    case API_PROFILE_API_KEY_POST;
    case API_PROFILE_API_KEY_DELETE;
    case API_PROFILE_PASSWORD;
    case API_PROFILE_WEBAUTHN;
    case API_PROFILE_WEBAUTHN_OPTIONS;
    case API_PROFILE_WEBAUTHN_POST;
    case API_PROFILE_WEBAUTHN_DELETE;
    case API_USER_PROFILE;
    case API_TAGME_RANDOM;
    case PROJECTS;
    case PROJECT_BOARD;
    case PROJECT_EDIT;
    case PROJECT_SEARCH;
    case API_PROJECTS;
    case API_PROJECTS_POST;
    case API_PROJECT;
    case API_PROJECT_UPDATE;
    case API_PROJECT_MEMBERS;
    case API_PROJECT_MEMBER_REMOVE;
    case API_PROJECT_TRANSFER;
    case API_PROJECT_STATES;
    case API_PROJECT_STATES_POST;
    case API_PROJECT_STATE_REMOVE;
    case API_PROJECT_FIELDS;
    case API_PROJECT_FIELD_UPDATE;
    case API_PROJECT_FIELD_REMOVE;
    case API_PROJECT_BOARD;
    case API_PROJECT_TASKS;
    case API_PROJECT_TASK_SEARCH;
    case API_PROJECT_TASK_SUGGEST;
    case API_PROJECT_TASK;
    case API_PROJECT_TASK_UPDATE;
    case API_PROJECT_TASK_DELETE;
    case API_PROJECT_TASK_ADD_PROJECT;
    case API_PROJECT_TASK_REMOVE_PROJECT;
    case API_PROJECT_TASK_ADD_DEPENDENCY;
    case API_PROJECT_TASK_REMOVE_DEPENDENCY;
    case API_PROJECT_TASK_STATE;
    case API_PROJECT_TASK_COMMENTS;
    case API_PROJECT_TASK_COMMENTS_POST;
    case API_PROJECT_TASK_COMMENT_UPDATE;
    case API_PROJECT_TASK_COMMENT_DELETE;
    case API_PROJECT_TASK_COMMENT_DECISION;
    case EXPENSE_CALCULATOR;
    case API_EXPENSE_CALCULATIONS;
    case API_EXPENSE_CALCULATIONS_POST;
    case API_EXPENSE_CALCULATION;
    case API_EXPENSE_CALCULATION_TRANSACTIONS_POST;
    case API_EXPENSE_CALCULATION_TRANSACTION_UPDATE;
    case API_EXPENSE_CALCULATION_TRANSACTION_DELETE;
    case API_EXPENSE_CALCULATION_SUMMARY;
    case API_SHARE_LINKS;
    case API_SHARE_LINKS_POST;
    case API_SHARE_LINK_DELETE;
    case API_SHARED_EXPENSE_CALCULATION;
    case API_SHARED_EXPENSE_CALCULATION_SUMMARY;

    public function path(): string
    {
        return match ($this) {
            self::START_PAGE => '/',
            self::HEALTHZ => '/healthz',
            self::CLIENT_IP => '/client-ip',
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
            self::GLOBAL_SETTINGS => '/internal/settings',
            self::API_SESSION => '/api/session',
            self::API_SESSION_QUICK_TAGS => '/api/session/quick-tags',
            self::API_LOGIN_WEBAUTHN_OPTIONS => '/api/login/webauthn/options',
            self::API_LOGIN_WEBAUTHN => '/api/login/webauthn',
            self::API_REAUTH_OPTIONS => '/api/reauth/options',
            self::API_REAUTH => '/api/reauth',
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
            self::API_IMAGE_RATING => '/api/image/rating',
            self::API_TAG_SUGGESTIONS => '/api/tag-suggestions',
            self::API_TAG_SUGGESTION_QUEUE => '/api/tag-suggestions/queue',
            self::API_TAG_SUGGESTION_APPROVE => '/api/tag-suggestions/approve',
            self::API_TAG_SUGGESTION_REJECT => '/api/tag-suggestions/reject',
            self::API_AUDIT_LOG => '/api/audit-log',
            self::API_GLOBAL_SETTINGS,
            self::API_GLOBAL_SETTINGS_POST => '/api/global-settings',
            self::API_USERS => '/api/users',
            self::API_USERS_UPDATE => '/api/users/update',
            self::API_USERS_WEBAUTHN_RESET => '/api/users/webauthn/reset',
            self::API_PROFILE => '/api/profile',
            self::API_PROFILE_THEME => '/api/profile/theme',
            self::API_PROFILE_BLACKLISTED_TAGS => '/api/profile/blacklisted-tags',
            self::API_PROFILE_API_KEY_POST,
            self::API_PROFILE_API_KEY_DELETE => '/api/profile/api-key',
            self::API_PROFILE_PASSWORD => '/api/profile/password',
            self::API_PROFILE_WEBAUTHN,
            self::API_PROFILE_WEBAUTHN_POST => '/api/profile/webauthn',
            self::API_PROFILE_WEBAUTHN_OPTIONS => '/api/profile/webauthn/options',
            self::API_PROFILE_WEBAUTHN_DELETE => '/api/profile/webauthn/{credentialId}',
            self::API_USER_PROFILE => '/api/user/profile',
            self::API_TAGME_RANDOM => '/api/tagme/random',
            self::PROJECTS => '/projects',
            self::PROJECT_BOARD => '/projects/board',
            self::PROJECT_EDIT => '/projects/edit',
            self::PROJECT_SEARCH => '/projects/search',
            self::API_PROJECTS,
            self::API_PROJECTS_POST => '/api/projects',
            self::API_PROJECT,
            self::API_PROJECT_UPDATE => '/api/projects/{projectId}',
            self::API_PROJECT_MEMBERS => '/api/projects/{projectId}/members',
            self::API_PROJECT_MEMBER_REMOVE => '/api/projects/{projectId}/members/remove',
            self::API_PROJECT_TRANSFER => '/api/projects/{projectId}/transfer',
            self::API_PROJECT_STATES,
            self::API_PROJECT_STATES_POST => '/api/projects/{projectId}/states',
            self::API_PROJECT_STATE_REMOVE => '/api/projects/{projectId}/states/remove',
            self::API_PROJECT_FIELDS => '/api/projects/{projectId}/fields',
            self::API_PROJECT_FIELD_UPDATE => '/api/projects/{projectId}/fields/{fieldId}',
            self::API_PROJECT_FIELD_REMOVE => '/api/projects/{projectId}/fields/remove',
            self::API_PROJECT_BOARD => '/api/projects/{projectId}/board',
            self::API_PROJECT_TASKS => '/api/projects/tasks',
            self::API_PROJECT_TASK_SEARCH => '/api/projects/tasks/search',
            self::API_PROJECT_TASK_SUGGEST => '/api/projects/tasks/suggest',
            self::API_PROJECT_TASK,
            self::API_PROJECT_TASK_UPDATE,
            self::API_PROJECT_TASK_DELETE => '/api/projects/tasks/{taskId}',
            self::API_PROJECT_TASK_ADD_PROJECT => '/api/projects/tasks/{taskId}/projects',
            self::API_PROJECT_TASK_REMOVE_PROJECT => '/api/projects/tasks/{taskId}/projects/remove',
            self::API_PROJECT_TASK_ADD_DEPENDENCY => '/api/projects/tasks/{taskId}/dependencies',
            self::API_PROJECT_TASK_REMOVE_DEPENDENCY => '/api/projects/tasks/{taskId}/dependencies/remove',
            self::API_PROJECT_TASK_STATE => '/api/projects/{projectId}/tasks/{taskId}/state',
            self::API_PROJECT_TASK_COMMENTS,
            self::API_PROJECT_TASK_COMMENTS_POST => '/api/projects/tasks/{taskId}/comments',
            self::API_PROJECT_TASK_COMMENT_UPDATE,
            self::API_PROJECT_TASK_COMMENT_DELETE => '/api/projects/tasks/{taskId}/comments/{commentId}',
            self::API_PROJECT_TASK_COMMENT_DECISION => '/api/projects/tasks/{taskId}/comments/{commentId}/decision',
            self::EXPENSE_CALCULATOR => '/expense-calculator',
            self::API_EXPENSE_CALCULATIONS,
            self::API_EXPENSE_CALCULATIONS_POST => '/api/expense-calculator/calculations',
            self::API_EXPENSE_CALCULATION => '/api/expense-calculator/calculations/{calculationId}',
            self::API_EXPENSE_CALCULATION_TRANSACTIONS_POST =>
                '/api/expense-calculator/calculations/{calculationId}/transactions',
            self::API_EXPENSE_CALCULATION_TRANSACTION_UPDATE,
            self::API_EXPENSE_CALCULATION_TRANSACTION_DELETE =>
                '/api/expense-calculator/calculations/{calculationId}/transactions/{transactionId}',
            self::API_EXPENSE_CALCULATION_SUMMARY =>
                '/api/expense-calculator/calculations/{calculationId}/summary',
            self::API_SHARE_LINKS,
            self::API_SHARE_LINKS_POST => '/api/share-links',
            self::API_SHARE_LINK_DELETE => '/api/share-links/{shareLinkId}',
            self::API_SHARED_EXPENSE_CALCULATION => '/api/shared/expense-calculator/calculation',
            self::API_SHARED_EXPENSE_CALCULATION_SUMMARY => '/api/shared/expense-calculator/summary',
        };
    }
}

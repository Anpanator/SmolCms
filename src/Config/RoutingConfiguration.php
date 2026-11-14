<?php

declare(strict_types=1);

namespace SmolCms\Config;


use SmolCms\Controller\AuditLogController;
use SmolCms\Controller\AuthController;
use SmolCms\Controller\HealthController;
use SmolCms\Controller\ImageApiController;
use SmolCms\Controller\ImageDeleteQueueController;
use SmolCms\Controller\ImageFileController;
use SmolCms\Controller\ImageReviewController;
use SmolCms\Controller\ImageTagController;
use SmolCms\Controller\ImageUploadController;
use SmolCms\Controller\IndexController;
use SmolCms\Controller\ProfileController;
use SmolCms\Controller\RegisterController;
use SmolCms\Controller\TagApiController;
use SmolCms\Controller\TagmeController;
use SmolCms\Controller\TagSuggestionController;
use SmolCms\Controller\UserManagementController;
use SmolCms\Controller\UserProfileController;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\RouteEnum;

class RoutingConfiguration
{
    /** @var array<string, Route> */
    private array $routes;

    /**
     * RoutingConfiguration constructor.
     */
    public function __construct()
    {
        $this->routes = [
            RouteEnum::START_PAGE->name => new Route(
                path: RouteEnum::START_PAGE->path(),
                method: HttpMethod::GET,
                controller: IndexController::class
            ),
            RouteEnum::HEALTHZ->name => new Route(
                path: RouteEnum::HEALTHZ->path(),
                method: HttpMethod::GET,
                controller: HealthController::class,
            ),
            RouteEnum::LOGIN->name => new Route(
                path: RouteEnum::LOGIN->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::REGISTER->name => new Route(
                path: RouteEnum::REGISTER->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::SETTINGS->name => new Route(
                path: RouteEnum::SETTINGS->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::UPLOAD_IMAGE->name => new Route(
                path: RouteEnum::UPLOAD_IMAGE->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::API_SESSION->name => new Route(
                path: RouteEnum::API_SESSION->path(),
                method: HttpMethod::GET,
                controller: AuthController::class,
                handler: 'getSessionAction'
            ),
            RouteEnum::API_SESSION_QUICK_TAGS->name => new Route(
                path: RouteEnum::API_SESSION_QUICK_TAGS->path(),
                method: HttpMethod::POST,
                controller: AuthController::class,
                handler: 'setQuickTagsAction',
            ),
            RouteEnum::LOGIN_POST->name => new Route(
                path: RouteEnum::LOGIN_POST->path(),
                method: HttpMethod::POST,
                controller: AuthController::class
            ),
            RouteEnum::REGISTER_POST->name => new Route(
                path: RouteEnum::REGISTER_POST->path(),
                method: HttpMethod::POST,
                controller: RegisterController::class,
            ),
            RouteEnum::SETTINGS_POST->name => new Route(
                path: RouteEnum::SETTINGS_POST->path(),
                method: HttpMethod::POST,
                controller: UserProfileController::class,
            ),
            RouteEnum::LOGOUT->name => new Route(
                path: RouteEnum::LOGOUT->path(),
                method: HttpMethod::POST,
                controller: AuthController::class,
                handler: 'logoutAction'
            ),
            RouteEnum::UPLOAD_IMAGE_POST->name => new Route(
                path: RouteEnum::UPLOAD_IMAGE_POST->path(),
                method: HttpMethod::POST,
                controller: ImageUploadController::class,
            ),
            RouteEnum::UPLOAD_IMAGE_OPTIONS->name => new Route(
                path: RouteEnum::UPLOAD_IMAGE_OPTIONS->path(),
                method: HttpMethod::OPTIONS,
                controller: ImageUploadController::class,
                handler: 'optionsAction',
            ),
            RouteEnum::IMAGE_DISPLAY->name => new Route(
                path: RouteEnum::IMAGE_DISPLAY->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::IMAGE_REVIEW->name => new Route(
                path: RouteEnum::IMAGE_REVIEW->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::TAGS_PAGE->name => new Route(
                path: RouteEnum::TAGS_PAGE->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::TAG_QUEUE->name => new Route(
                path: RouteEnum::TAG_QUEUE->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::DELETE_QUEUE->name => new Route(
                path: RouteEnum::DELETE_QUEUE->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::TAGME_QUEUE->name => new Route(
                path: RouteEnum::TAGME_QUEUE->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::USER_MANAGEMENT->name => new Route(
                path: RouteEnum::USER_MANAGEMENT->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::USER_PROFILE->name => new Route(
                path: RouteEnum::USER_PROFILE->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::AUDIT_LOG->name => new Route(
                path: RouteEnum::AUDIT_LOG->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::API_IMAGES->name => new Route(
                path: RouteEnum::API_IMAGES->path(),
                method: HttpMethod::GET,
                controller: ImageApiController::class,
                handler: 'getImageListAction',
            ),
            RouteEnum::API_IMAGE_DETAIL->name => new Route(
                path: RouteEnum::API_IMAGE_DETAIL->path(),
                method: HttpMethod::GET,
                controller: ImageApiController::class,
                handler: 'getImageDetailAction',
            ),
            RouteEnum::API_IMAGE_NEIGHBOR->name => new Route(
                path: RouteEnum::API_IMAGE_NEIGHBOR->path(),
                method: HttpMethod::GET,
                controller: ImageApiController::class,
                handler: 'getImageNeighborAction',
            ),
            RouteEnum::API_TAG_SUGGEST->name => new Route(
                path: RouteEnum::API_TAG_SUGGEST->path(),
                method: HttpMethod::GET,
                controller: TagApiController::class,
                handler: 'getSuggestionsAction',
            ),
            RouteEnum::API_TAGS->name => new Route(
                path: RouteEnum::API_TAGS->path(),
                method: HttpMethod::GET,
                controller: TagApiController::class,
                handler: 'getListAction',
            ),
            RouteEnum::API_TAGS_QUICK->name => new Route(
                path: RouteEnum::API_TAGS_QUICK->path(),
                method: HttpMethod::GET,
                controller: TagApiController::class,
                handler: 'getQuickTagsAction',
            ),
            RouteEnum::API_TAGS_POST->name => new Route(
                path: RouteEnum::API_TAGS_POST->path(),
                method: HttpMethod::POST,
                controller: TagApiController::class,
                handler: 'createTagAction',
            ),
            RouteEnum::API_TAG_CATEGORIES->name => new Route(
                path: RouteEnum::API_TAG_CATEGORIES->path(),
                method: HttpMethod::GET,
                controller: TagApiController::class,
                handler: 'getCategoriesAction',
            ),
            RouteEnum::API_TAG_CATEGORIES_POST->name => new Route(
                path: RouteEnum::API_TAG_CATEGORIES_POST->path(),
                method: HttpMethod::POST,
                controller: TagApiController::class,
                handler: 'createCategoryAction',
            ),
            RouteEnum::API_TAG_DELETE->name => new Route(
                path: RouteEnum::API_TAG_DELETE->path(),
                method: HttpMethod::POST,
                controller: TagApiController::class,
                handler: 'deleteTagAction',
            ),
            RouteEnum::API_IMAGE_SAMPLE->name => new Route(
                path: RouteEnum::API_IMAGE_SAMPLE->path(),
                method: HttpMethod::GET,
                controller: ImageFileController::class,
                handler: 'sampleAction',
            ),
            RouteEnum::API_IMAGE_DOWNLOAD->name => new Route(
                path: RouteEnum::API_IMAGE_DOWNLOAD->path(),
                method: HttpMethod::GET,
                controller: ImageFileController::class,
                handler: 'downloadAction',
            ),
            RouteEnum::API_REVIEW_QUEUE->name => new Route(
                path: RouteEnum::API_REVIEW_QUEUE->path(),
                method: HttpMethod::GET,
                controller: ImageReviewController::class,
                handler: 'queueAction',
            ),
            RouteEnum::API_REVIEW_APPROVE->name => new Route(
                path: RouteEnum::API_REVIEW_APPROVE->path(),
                method: HttpMethod::POST,
                controller: ImageReviewController::class,
                handler: 'approveAction',
            ),
            RouteEnum::API_REVIEW_REJECT->name => new Route(
                path: RouteEnum::API_REVIEW_REJECT->path(),
                method: HttpMethod::POST,
                controller: ImageReviewController::class,
                handler: 'rejectAction',
            ),
            RouteEnum::API_IMAGE_DELETE->name => new Route(
                path: RouteEnum::API_IMAGE_DELETE->path(),
                method: HttpMethod::POST,
                controller: ImageReviewController::class,
                handler: 'deleteAction',
            ),
            RouteEnum::API_DELETE_QUEUE->name => new Route(
                path: RouteEnum::API_DELETE_QUEUE->path(),
                method: HttpMethod::GET,
                controller: ImageDeleteQueueController::class,
                handler: 'queueAction',
            ),
            RouteEnum::API_DELETE_QUEUE_DELETE->name => new Route(
                path: RouteEnum::API_DELETE_QUEUE_DELETE->path(),
                method: HttpMethod::POST,
                controller: ImageDeleteQueueController::class,
                handler: 'deleteAction',
            ),
            RouteEnum::API_DELETE_QUEUE_DELETE_ALL->name => new Route(
                path: RouteEnum::API_DELETE_QUEUE_DELETE_ALL->path(),
                method: HttpMethod::POST,
                controller: ImageDeleteQueueController::class,
                handler: 'deleteAllAction',
            ),
            RouteEnum::API_DELETE_QUEUE_RESTORE->name => new Route(
                path: RouteEnum::API_DELETE_QUEUE_RESTORE->path(),
                method: HttpMethod::POST,
                controller: ImageDeleteQueueController::class,
                handler: 'restoreAction',
            ),
            RouteEnum::API_IMAGE_TAGS->name => new Route(
                path: RouteEnum::API_IMAGE_TAGS->path(),
                method: HttpMethod::POST,
                controller: ImageTagController::class,
                handler: 'addAction',
            ),
            RouteEnum::API_IMAGE_TAGS_REMOVE->name => new Route(
                path: RouteEnum::API_IMAGE_TAGS_REMOVE->path(),
                method: HttpMethod::POST,
                controller: ImageTagController::class,
                handler: 'removeAction',
            ),
            RouteEnum::API_TAG_SUGGESTIONS->name => new Route(
                path: RouteEnum::API_TAG_SUGGESTIONS->path(),
                method: HttpMethod::POST,
                controller: TagSuggestionController::class,
                handler: 'createAction',
            ),
            RouteEnum::API_TAG_SUGGESTION_QUEUE->name => new Route(
                path: RouteEnum::API_TAG_SUGGESTION_QUEUE->path(),
                method: HttpMethod::GET,
                controller: TagSuggestionController::class,
                handler: 'queueAction',
            ),
            RouteEnum::API_TAG_SUGGESTION_APPROVE->name => new Route(
                path: RouteEnum::API_TAG_SUGGESTION_APPROVE->path(),
                method: HttpMethod::POST,
                controller: TagSuggestionController::class,
                handler: 'approveAction',
            ),
            RouteEnum::API_TAG_SUGGESTION_REJECT->name => new Route(
                path: RouteEnum::API_TAG_SUGGESTION_REJECT->path(),
                method: HttpMethod::POST,
                controller: TagSuggestionController::class,
                handler: 'rejectAction',
            ),
            RouteEnum::API_AUDIT_LOG->name => new Route(
                path: RouteEnum::API_AUDIT_LOG->path(),
                method: HttpMethod::GET,
                controller: AuditLogController::class,
                handler: 'getAction',
            ),
            RouteEnum::API_USERS->name => new Route(
                path: RouteEnum::API_USERS->path(),
                method: HttpMethod::GET,
                controller: UserManagementController::class,
                handler: 'getListAction',
            ),
            RouteEnum::API_USERS_UPDATE->name => new Route(
                path: RouteEnum::API_USERS_UPDATE->path(),
                method: HttpMethod::POST,
                controller: UserManagementController::class,
                handler: 'updateAction',
            ),
            RouteEnum::API_PROFILE->name => new Route(
                path: RouteEnum::API_PROFILE->path(),
                method: HttpMethod::GET,
                controller: ProfileController::class,
                handler: 'getAction',
            ),
            RouteEnum::API_PROFILE_API_KEY_POST->name => new Route(
                path: RouteEnum::API_PROFILE_API_KEY_POST->path(),
                method: HttpMethod::POST,
                controller: ProfileController::class,
                handler: 'generateApiKeyAction',
            ),
            RouteEnum::API_PROFILE_API_KEY_DELETE->name => new Route(
                path: RouteEnum::API_PROFILE_API_KEY_DELETE->path(),
                method: HttpMethod::DELETE,
                controller: ProfileController::class,
                handler: 'deleteApiKeyAction',
            ),
            RouteEnum::API_USER_PROFILE->name => new Route(
                path: RouteEnum::API_USER_PROFILE->path(),
                method: HttpMethod::GET,
                controller: ProfileController::class,
                handler: 'getUserAction',
            ),
            RouteEnum::API_TAGME_RANDOM->name => new Route(
                path: RouteEnum::API_TAGME_RANDOM->path(),
                method: HttpMethod::GET,
                controller: TagmeController::class,
                handler: 'getRandomAction',
            ),
        ];
    }

    /**
     * @return array<string, Route>
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }
}

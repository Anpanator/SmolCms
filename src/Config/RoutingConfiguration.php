<?php

declare(strict_types=1);

namespace SmolCms\Config;


use SmolCms\Controller\AuditLogController;
use SmolCms\Controller\AuthController;
use SmolCms\Controller\ClientIpController;
use SmolCms\Controller\ExpenseCalculator\ExpenseCalculatorController;
use SmolCms\Controller\GlobalSettingsController;
use SmolCms\Controller\HealthController;
use SmolCms\Controller\ImageApiController;
use SmolCms\Controller\ImageDeleteQueueController;
use SmolCms\Controller\ImageFileController;
use SmolCms\Controller\ImageRatingController;
use SmolCms\Controller\ImageReviewController;
use SmolCms\Controller\ImageTagController;
use SmolCms\Controller\ImageUploadController;
use SmolCms\Controller\IndexController;
use SmolCms\Controller\ProfileController;
use SmolCms\Controller\ProfilePasswordController;
use SmolCms\Controller\ProfileWebAuthnController;
use SmolCms\Controller\Project\ProjectController;
use SmolCms\Controller\ReauthController;
use SmolCms\Controller\Project\TaskController;
use SmolCms\Controller\RegisterController;
use SmolCms\Controller\Shared\SharedExpenseCalculatorController;
use SmolCms\Controller\ShareLink\ShareLinkController;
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
            RouteEnum::CLIENT_IP->name => new Route(
                path: RouteEnum::CLIENT_IP->path(),
                method: HttpMethod::GET,
                controller: ClientIpController::class,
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
            RouteEnum::API_LOGIN_WEBAUTHN_OPTIONS->name => new Route(
                path: RouteEnum::API_LOGIN_WEBAUTHN_OPTIONS->path(),
                method: HttpMethod::POST,
                controller: AuthController::class,
                handler: 'webAuthnOptionsAction',
            ),
            RouteEnum::API_LOGIN_WEBAUTHN->name => new Route(
                path: RouteEnum::API_LOGIN_WEBAUTHN->path(),
                method: HttpMethod::POST,
                controller: AuthController::class,
                handler: 'webAuthnLoginAction',
            ),
            RouteEnum::API_REAUTH_OPTIONS->name => new Route(
                path: RouteEnum::API_REAUTH_OPTIONS->path(),
                method: HttpMethod::POST,
                controller: ReauthController::class,
                handler: 'optionsAction',
            ),
            RouteEnum::API_REAUTH->name => new Route(
                path: RouteEnum::API_REAUTH->path(),
                method: HttpMethod::POST,
                controller: ReauthController::class,
                handler: 'postAction',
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
            RouteEnum::GLOBAL_SETTINGS->name => new Route(
                path: RouteEnum::GLOBAL_SETTINGS->path(),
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
            RouteEnum::API_IMAGE_RATING->name => new Route(
                path: RouteEnum::API_IMAGE_RATING->path(),
                method: HttpMethod::POST,
                controller: ImageRatingController::class,
                handler: 'updateAction',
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
            RouteEnum::API_GLOBAL_SETTINGS->name => new Route(
                path: RouteEnum::API_GLOBAL_SETTINGS->path(),
                method: HttpMethod::GET,
                controller: GlobalSettingsController::class,
                handler: 'getAction',
            ),
            RouteEnum::API_GLOBAL_SETTINGS_POST->name => new Route(
                path: RouteEnum::API_GLOBAL_SETTINGS_POST->path(),
                method: HttpMethod::POST,
                controller: GlobalSettingsController::class,
                handler: 'postAction',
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
            RouteEnum::API_USERS_WEBAUTHN_RESET->name => new Route(
                path: RouteEnum::API_USERS_WEBAUTHN_RESET->path(),
                method: HttpMethod::POST,
                controller: UserManagementController::class,
                handler: 'resetWebAuthnAction',
            ),
            RouteEnum::API_PROFILE->name => new Route(
                path: RouteEnum::API_PROFILE->path(),
                method: HttpMethod::GET,
                controller: ProfileController::class,
                handler: 'getAction',
            ),
            RouteEnum::API_PROFILE_THEME->name => new Route(
                path: RouteEnum::API_PROFILE_THEME->path(),
                method: HttpMethod::PATCH,
                controller: UserProfileController::class,
                handler: 'patchThemeAction',
            ),
            RouteEnum::API_PROFILE_BLACKLISTED_TAGS->name => new Route(
                path: RouteEnum::API_PROFILE_BLACKLISTED_TAGS->path(),
                method: HttpMethod::POST,
                controller: UserProfileController::class,
                handler: 'updateBlacklistedTagsAction',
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
            RouteEnum::API_PROFILE_PASSWORD->name => new Route(
                path: RouteEnum::API_PROFILE_PASSWORD->path(),
                method: HttpMethod::POST,
                controller: ProfilePasswordController::class,
                handler: 'postAction',
            ),
            RouteEnum::API_PROFILE_WEBAUTHN->name => new Route(
                path: RouteEnum::API_PROFILE_WEBAUTHN->path(),
                method: HttpMethod::GET,
                controller: ProfileWebAuthnController::class,
                handler: 'getAction',
            ),
            RouteEnum::API_PROFILE_WEBAUTHN_OPTIONS->name => new Route(
                path: RouteEnum::API_PROFILE_WEBAUTHN_OPTIONS->path(),
                method: HttpMethod::POST,
                controller: ProfileWebAuthnController::class,
                handler: 'optionsAction',
            ),
            RouteEnum::API_PROFILE_WEBAUTHN_POST->name => new Route(
                path: RouteEnum::API_PROFILE_WEBAUTHN_POST->path(),
                method: HttpMethod::POST,
                controller: ProfileWebAuthnController::class,
                handler: 'registerAction',
            ),
            RouteEnum::API_PROFILE_WEBAUTHN_DELETE->name => new Route(
                path: RouteEnum::API_PROFILE_WEBAUTHN_DELETE->path(),
                method: HttpMethod::DELETE,
                controller: ProfileWebAuthnController::class,
                handler: 'deleteAction',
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
            RouteEnum::PROJECTS->name => new Route(
                path: RouteEnum::PROJECTS->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::PROJECT_BOARD->name => new Route(
                path: RouteEnum::PROJECT_BOARD->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::PROJECT_EDIT->name => new Route(
                path: RouteEnum::PROJECT_EDIT->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::PROJECT_SEARCH->name => new Route(
                path: RouteEnum::PROJECT_SEARCH->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::API_PROJECTS->name => new Route(
                path: RouteEnum::API_PROJECTS->path(),
                method: HttpMethod::GET,
                controller: ProjectController::class,
                handler: 'getListAction',
            ),
            RouteEnum::API_PROJECTS_POST->name => new Route(
                path: RouteEnum::API_PROJECTS_POST->path(),
                method: HttpMethod::POST,
                controller: ProjectController::class,
                handler: 'createAction',
            ),
            RouteEnum::API_PROJECT->name => new Route(
                path: RouteEnum::API_PROJECT->path(),
                method: HttpMethod::GET,
                controller: ProjectController::class,
                handler: 'getAction',
            ),
            RouteEnum::API_PROJECT_UPDATE->name => new Route(
                path: RouteEnum::API_PROJECT_UPDATE->path(),
                method: HttpMethod::PATCH,
                controller: ProjectController::class,
                handler: 'updateAction',
            ),
            RouteEnum::API_PROJECT_MEMBERS->name => new Route(
                path: RouteEnum::API_PROJECT_MEMBERS->path(),
                method: HttpMethod::POST,
                controller: ProjectController::class,
                handler: 'addMemberAction',
            ),
            RouteEnum::API_PROJECT_MEMBER_REMOVE->name => new Route(
                path: RouteEnum::API_PROJECT_MEMBER_REMOVE->path(),
                method: HttpMethod::POST,
                controller: ProjectController::class,
                handler: 'removeMemberAction',
            ),
            RouteEnum::API_PROJECT_TRANSFER->name => new Route(
                path: RouteEnum::API_PROJECT_TRANSFER->path(),
                method: HttpMethod::POST,
                controller: ProjectController::class,
                handler: 'transferAction',
            ),
            RouteEnum::API_PROJECT_STATES->name => new Route(
                path: RouteEnum::API_PROJECT_STATES->path(),
                method: HttpMethod::GET,
                controller: ProjectController::class,
                handler: 'getStatesAction',
            ),
            RouteEnum::API_PROJECT_STATES_POST->name => new Route(
                path: RouteEnum::API_PROJECT_STATES_POST->path(),
                method: HttpMethod::POST,
                controller: ProjectController::class,
                handler: 'createStateAction',
            ),
            RouteEnum::API_PROJECT_STATE_REMOVE->name => new Route(
                path: RouteEnum::API_PROJECT_STATE_REMOVE->path(),
                method: HttpMethod::POST,
                controller: ProjectController::class,
                handler: 'removeStateAction',
            ),
            RouteEnum::API_PROJECT_FIELDS->name => new Route(
                path: RouteEnum::API_PROJECT_FIELDS->path(),
                method: HttpMethod::POST,
                controller: ProjectController::class,
                handler: 'createFieldAction',
            ),
            RouteEnum::API_PROJECT_FIELD_UPDATE->name => new Route(
                path: RouteEnum::API_PROJECT_FIELD_UPDATE->path(),
                method: HttpMethod::PATCH,
                controller: ProjectController::class,
                handler: 'updateFieldAction',
            ),
            RouteEnum::API_PROJECT_FIELD_REMOVE->name => new Route(
                path: RouteEnum::API_PROJECT_FIELD_REMOVE->path(),
                method: HttpMethod::POST,
                controller: ProjectController::class,
                handler: 'removeFieldAction',
            ),
            RouteEnum::API_PROJECT_BOARD->name => new Route(
                path: RouteEnum::API_PROJECT_BOARD->path(),
                method: HttpMethod::GET,
                controller: ProjectController::class,
                handler: 'getBoardAction',
            ),
            RouteEnum::API_PROJECT_TASKS->name => new Route(
                path: RouteEnum::API_PROJECT_TASKS->path(),
                method: HttpMethod::POST,
                controller: TaskController::class,
                handler: 'createAction',
            ),
            RouteEnum::API_PROJECT_TASK_SEARCH->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_SEARCH->path(),
                method: HttpMethod::GET,
                controller: TaskController::class,
                handler: 'searchAction',
            ),
            RouteEnum::API_PROJECT_TASK_SUGGEST->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_SUGGEST->path(),
                method: HttpMethod::GET,
                controller: TaskController::class,
                handler: 'suggestAction',
            ),
            RouteEnum::API_PROJECT_TASK->name => new Route(
                path: RouteEnum::API_PROJECT_TASK->path(),
                method: HttpMethod::GET,
                controller: TaskController::class,
                handler: 'getAction',
            ),
            RouteEnum::API_PROJECT_TASK_UPDATE->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_UPDATE->path(),
                method: HttpMethod::PATCH,
                controller: TaskController::class,
                handler: 'updateAction',
            ),
            RouteEnum::API_PROJECT_TASK_DELETE->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_DELETE->path(),
                method: HttpMethod::DELETE,
                controller: TaskController::class,
                handler: 'deleteAction',
            ),
            RouteEnum::API_PROJECT_TASK_ADD_PROJECT->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_ADD_PROJECT->path(),
                method: HttpMethod::POST,
                controller: TaskController::class,
                handler: 'addProjectAction',
            ),
            RouteEnum::API_PROJECT_TASK_REMOVE_PROJECT->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_REMOVE_PROJECT->path(),
                method: HttpMethod::POST,
                controller: TaskController::class,
                handler: 'removeProjectAction',
            ),
            RouteEnum::API_PROJECT_TASK_ADD_DEPENDENCY->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_ADD_DEPENDENCY->path(),
                method: HttpMethod::POST,
                controller: TaskController::class,
                handler: 'addDependencyAction',
            ),
            RouteEnum::API_PROJECT_TASK_REMOVE_DEPENDENCY->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_REMOVE_DEPENDENCY->path(),
                method: HttpMethod::POST,
                controller: TaskController::class,
                handler: 'removeDependencyAction',
            ),
            RouteEnum::API_PROJECT_TASK_STATE->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_STATE->path(),
                method: HttpMethod::POST,
                controller: TaskController::class,
                handler: 'updateStateAction',
            ),
            RouteEnum::API_PROJECT_TASK_COMMENTS->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_COMMENTS->path(),
                method: HttpMethod::GET,
                controller: TaskController::class,
                handler: 'getCommentsAction',
            ),
            RouteEnum::API_PROJECT_TASK_COMMENTS_POST->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_COMMENTS_POST->path(),
                method: HttpMethod::POST,
                controller: TaskController::class,
                handler: 'createCommentAction',
            ),
            RouteEnum::API_PROJECT_TASK_COMMENT_UPDATE->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_COMMENT_UPDATE->path(),
                method: HttpMethod::PATCH,
                controller: TaskController::class,
                handler: 'updateCommentAction',
            ),
            RouteEnum::API_PROJECT_TASK_COMMENT_DELETE->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_COMMENT_DELETE->path(),
                method: HttpMethod::DELETE,
                controller: TaskController::class,
                handler: 'deleteCommentAction',
            ),
            RouteEnum::API_PROJECT_TASK_COMMENT_DECISION->name => new Route(
                path: RouteEnum::API_PROJECT_TASK_COMMENT_DECISION->path(),
                method: HttpMethod::POST,
                controller: TaskController::class,
                handler: 'resolveDecisionAction',
            ),
            RouteEnum::EXPENSE_CALCULATOR->name => new Route(
                path: RouteEnum::EXPENSE_CALCULATOR->path(),
                method: HttpMethod::GET,
                controller: IndexController::class,
            ),
            RouteEnum::API_EXPENSE_CALCULATIONS->name => new Route(
                path: RouteEnum::API_EXPENSE_CALCULATIONS->path(),
                method: HttpMethod::GET,
                controller: ExpenseCalculatorController::class,
                handler: 'getCalculationsAction',
            ),
            RouteEnum::API_EXPENSE_CALCULATIONS_POST->name => new Route(
                path: RouteEnum::API_EXPENSE_CALCULATIONS_POST->path(),
                method: HttpMethod::POST,
                controller: ExpenseCalculatorController::class,
                handler: 'createCalculationAction',
            ),
            RouteEnum::API_EXPENSE_CALCULATION->name => new Route(
                path: RouteEnum::API_EXPENSE_CALCULATION->path(),
                method: HttpMethod::GET,
                controller: ExpenseCalculatorController::class,
                handler: 'getCalculationAction',
            ),
            RouteEnum::API_EXPENSE_CALCULATION_TRANSACTIONS_POST->name => new Route(
                path: RouteEnum::API_EXPENSE_CALCULATION_TRANSACTIONS_POST->path(),
                method: HttpMethod::POST,
                controller: ExpenseCalculatorController::class,
                handler: 'createTransactionAction',
            ),
            RouteEnum::API_EXPENSE_CALCULATION_TRANSACTION_UPDATE->name => new Route(
                path: RouteEnum::API_EXPENSE_CALCULATION_TRANSACTION_UPDATE->path(),
                method: HttpMethod::PATCH,
                controller: ExpenseCalculatorController::class,
                handler: 'updateTransactionAction',
            ),
            RouteEnum::API_EXPENSE_CALCULATION_TRANSACTION_DELETE->name => new Route(
                path: RouteEnum::API_EXPENSE_CALCULATION_TRANSACTION_DELETE->path(),
                method: HttpMethod::DELETE,
                controller: ExpenseCalculatorController::class,
                handler: 'deleteTransactionAction',
            ),
            RouteEnum::API_EXPENSE_CALCULATION_SUMMARY->name => new Route(
                path: RouteEnum::API_EXPENSE_CALCULATION_SUMMARY->path(),
                method: HttpMethod::GET,
                controller: ExpenseCalculatorController::class,
                handler: 'getSummaryAction',
            ),
            RouteEnum::API_SHARE_LINKS->name => new Route(
                path: RouteEnum::API_SHARE_LINKS->path(),
                method: HttpMethod::GET,
                controller: ShareLinkController::class,
                handler: 'getListAction',
            ),
            RouteEnum::API_SHARE_LINKS_POST->name => new Route(
                path: RouteEnum::API_SHARE_LINKS_POST->path(),
                method: HttpMethod::POST,
                controller: ShareLinkController::class,
                handler: 'createAction',
            ),
            RouteEnum::API_SHARE_LINK_DELETE->name => new Route(
                path: RouteEnum::API_SHARE_LINK_DELETE->path(),
                method: HttpMethod::DELETE,
                controller: ShareLinkController::class,
                handler: 'deleteAction',
            ),
            RouteEnum::API_SHARED_EXPENSE_CALCULATION->name => new Route(
                path: RouteEnum::API_SHARED_EXPENSE_CALCULATION->path(),
                method: HttpMethod::GET,
                controller: SharedExpenseCalculatorController::class,
                handler: 'getCalculationAction',
            ),
            RouteEnum::API_SHARED_EXPENSE_CALCULATION_SUMMARY->name => new Route(
                path: RouteEnum::API_SHARED_EXPENSE_CALCULATION_SUMMARY->path(),
                method: HttpMethod::GET,
                controller: SharedExpenseCalculatorController::class,
                handler: 'getSummaryAction',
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

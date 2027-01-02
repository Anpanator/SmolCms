<?php

declare(strict_types=1);

namespace SmolCms\Config;


use PDO;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Image\ImageType;
use SmolCms\Exception\ServiceConflictException;
use SmolCms\Service\Asset\AssetVersioningService;
use SmolCms\Service\Asset\JavaScriptIntegrityService;
use SmolCms\Service\Core\AllowedHosts;
use SmolCms\Service\Core\Authentication\ReauthenticationService;
use SmolCms\Service\Core\Authentication\WebAuthnLoginService;
use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\RequestSchemeResolver;
use SmolCms\Service\Core\TrustedProxyMatcher;
use SmolCms\Service\Core\Action\AuthorizationPreControllerAction;
use SmolCms\Service\Core\Action\ContentTypePreControllerAction;
use SmolCms\Service\Audit\AuditLogCleanupScheduler;
use SmolCms\Service\Core\CliCommand\AuditLogCleanupExecutor;
use SmolCms\Service\Core\CliCommand\BackupDatabaseExecutor;
use SmolCms\Service\Core\CliCommand\CleanupImageVariantsExecutor;
use SmolCms\Service\Core\CliCommand\RestoreDatabaseExecutor;
use SmolCms\Service\Core\CliCommand\WorkerExecutor;
use SmolCms\Service\Core\Action\PreControllerActionFacade;
use SmolCms\Service\Core\Action\RequestMappingPreControllerAction;
use SmolCms\Service\Core\Action\SameOriginPreControllerAction;
use SmolCms\Service\Core\Action\ValidationPreControllerAction;
use SmolCms\Service\Core\ApplicationStartupHandler;
use SmolCms\Service\Core\ApplicationValidator;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\CliCommand\GenerateAuditActionLabelsExecutor;
use SmolCms\Service\Core\CliCommand\GenerateJsIntegrityExecutor;
use SmolCms\Service\Core\CliCommand\GenerateMigrationExecutor;
use SmolCms\Service\Core\CliCommand\GenerateOpenApiExecutor;
use SmolCms\Service\Core\CliCommand\GenerateValidationContractExecutor;
use SmolCms\Service\Core\CliCommand\InitializeDatabaseExecutor;
use SmolCms\Service\Core\CliCommand\MigrationsExecutor;
use SmolCms\Service\Core\CliCommand\ProcessImagesExecutor;
use SmolCms\Service\Core\CliCommand\ProjectCleanupExecutor;
use SmolCms\Service\Core\CliCommand\ValidateApplicationExecutor;
use SmolCms\Service\Core\CliCommand\VersionAssetsExecutor;
use SmolCms\Service\Core\CliCommandHandler;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\Service\Core\DeployedCommitHash;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\Core\Session\SessionHandler;
use SmolCms\Service\Core\Session\SessionSecurityService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Core\Startup\CheckClientVersionStartupAction;
use SmolCms\Service\Core\Startup\RegisterSessionHandlerStartupAction;
use SmolCms\Service\Core\Startup\RestrictDirectoryAccessStartupAction;
use SmolCms\Service\Core\Startup\ResumeSessionStartupAction;
use SmolCms\Service\Core\Startup\SetSecurityHeadersStartupAction;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\ExpenseCalculationEntityService;
use SmolCms\Service\DB\ExpenseTransactionEntityService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\DB\ShareLinkEntityService;
use SmolCms\Service\DB\TagApprovalService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\DB\WebAuthnCredentialEntityService;
use SmolCms\Service\ExpenseCalculator\ExpenseCalculatorService;
use SmolCms\Service\ExpenseCalculator\ExpenseRecurrenceService;
use SmolCms\Service\ShareLink\ExpenseCalculatorShareLinkPolicy;
use SmolCms\Service\ShareLink\ShareLinkAccessService;
use SmolCms\Service\ShareLink\ShareLinkPageRegistry;
use SmolCms\Service\ShareLink\ShareLinkService;
use SmolCms\Service\ShareLink\ShareLinkSignatureService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\AvifImageTypeDetector;
use SmolCms\Service\Image\GdImageProcessor;
use SmolCms\Service\Image\ImageFileCleanupService;
use SmolCms\Service\Image\ImageOriginalCleanupService;
use SmolCms\Service\Image\ImageProcessingService;
use SmolCms\Service\Image\ImageProcessorFacade;
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\Service\Image\ImageReviewService;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\Service\Image\ImageTypeDetectionFacade;
use SmolCms\Service\Image\ImageVariantCleanupService;
use SmolCms\Service\Image\ImageVariantCommitter;
use SmolCms\Service\Image\ImageVariantGenerator;
use SmolCms\Service\Image\JpegImageTypeDetector;
use SmolCms\Service\Image\PngImageTypeDetector;
use SmolCms\Service\Image\WebpImageTypeDetector;
use SmolCms\Service\Project\ProjectCleanupService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagQueryService;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Tag\TagSuggestionService;
use SmolCms\Service\Validation\ImageUploadValidator;
use SmolCms\Service\Validation\Validator;
use SmolCms\Service\WebAuthn\WebAuthnCeremonyService;

class CoreServiceConfiguration
{
    /** @var array<string, Service> */
    private array $services;

    public function __construct()
    {
        $services = [
            // Validation attributes receive the container through the Validator so that
            // rules can look up services (e.g. whether a tag category exists).
            new Service(
                identifier: Validator::class,
                parameters: [
                    ServiceBuilder::class,
                ]
            ),
            new Service(
                identifier: PDO::class,
                class: DatabaseConnection::class,
                parameters: [
                    'dsn' => 'sqlite:' . DATABASE_FILE,
                ]
            ),
            new Service(
                identifier: LoggingService::class,
                parameters: [
                    INFO_LOG_FILE_PATH,
                    ERROR_LOG_FILE_PATH,
                    ContextService::class,
                ]
            ),
            new Service(
                identifier: RestrictDirectoryAccessStartupAction::class,
                parameters: [
                    ...FS_DIRECTORY_WHITELIST
                ]
            ),
            new Service(
                identifier: DeployedCommitHash::class,
            ),
            new Service(
                identifier: RequestInput::class,
            ),
            new Service(
                identifier: CheckClientVersionStartupAction::class,
                parameters: [
                    DeployedCommitHash::class,
                    ContextService::class,
                    RequestInput::class,
                ]
            ),
            // One trust boundary, one request input snapshot, and one parsed
            // allowlist feed the request URL, session cookie, and security
            // headers.
            new Service(
                identifier: TrustedProxyMatcher::class,
                parameters: [
                    TRUSTED_PROXIES,
                ]
            ),
            new Service(
                identifier: RequestSchemeResolver::class,
                parameters: [
                    TrustedProxyMatcher::class,
                    RequestInput::class,
                ]
            ),
            new Service(
                identifier: AllowedHosts::class,
                parameters: [
                    ALLOWED_HOSTS,
                ]
            ),
            new Service(
                identifier: SetSecurityHeadersStartupAction::class,
                parameters: [
                    'schemeResolver' => RequestSchemeResolver::class,
                ]
            ),
            new Service(
                identifier: SessionService::class,
                parameters: [
                    'cookieSecure' => SESSION_COOKIE_SECURE,
                    'auditLogService' => AuditLogService::class,
                    'sessionEntityService' => SessionEntityService::class,
                    'schemeResolver' => RequestSchemeResolver::class,
                    'securityService' => SessionSecurityService::class,
                    'clock' => Clock::class,
                    'sessionHandler' => SessionHandler::class,
                    'requestInput' => RequestInput::class,
                ]
            ),
            new Service(
                identifier: SessionHandler::class,
                parameters: [
                    SessionEntityService::class,
                    Validator::class,
                    SessionSecurityService::class,
                ]
            ),
            new Service(
                identifier: CorsService::class,
                parameters: [
                    HandlerMetadata::class,
                    ALLOWED_ORIGINS,
                ]
            ),
            new Service(
                identifier: FileSystemAccessService::class,
                parameters: [
                    ...FS_APP_LEVEL_WHITELIST
                ]
            ),
            // Privileged CLI operations use a broader allowlist that includes
            // private/db for the backup/restore commands.
            new Service(
                class: FileSystemAccessService::class,
                name: 'cli',
                parameters: [
                    ...FS_CLI_LEVEL_WHITELIST
                ]
            ),
            new Service(
                identifier: JavaScriptIntegrityService::class,
                parameters: [
                    FileSystemAccessService::class,
                    ROOT_DIR . '/public/js',
                ]
            ),
            new Service(
                identifier: AssetVersioningService::class,
                parameters: [
                    FileSystemAccessService::class,
                    DeployedCommitHash::class,
                    ROOT_DIR . '/private/assets/index.html',
                    ROOT_DIR . '/public/js',
                    ROOT_DIR . '/public/css',
                ]
            ),
            new Service(
                identifier: VersionAssetsExecutor::class,
                parameters: [
                    AssetVersioningService::class,
                ]
            ),
            new Service(
                identifier: ApplicationStartupHandler::class,
                parameters: [
                    RestrictDirectoryAccessStartupAction::class,
                    CheckClientVersionStartupAction::class,
                    RegisterSessionHandlerStartupAction::class,
                    ResumeSessionStartupAction::class,
                    SetSecurityHeadersStartupAction::class,
                ]
            ),
            // Pre-controller order (documented in docs/precontrolleraction-chain.adoc):
            // same-origin -> content type -> authorization -> request mapping -> validation.
            new Service(
                identifier: PreControllerActionFacade::class,
                parameters: [
                    SameOriginPreControllerAction::class,
                    ContentTypePreControllerAction::class,
                    AuthorizationPreControllerAction::class,
                    RequestMappingPreControllerAction::class,
                    ValidationPreControllerAction::class,
                ]
            ),
            new Service(
                identifier: MigrationsExecutor::class,
                parameters: [
                    MIGRATION_DIR,
                    PDO::class,
                    FileSystemAccessService::class,
                ]
            ),
            new Service(
                identifier: BackupDatabaseExecutor::class,
                parameters: [
                    PDO::class,
                    DATABASE_FILE,
                    Service::identifierFor(FileSystemAccessService::class, 'cli'),
                ]
            ),
            new Service(
                identifier: RestoreDatabaseExecutor::class,
                parameters: [
                    DATABASE_FILE,
                    Service::identifierFor(FileSystemAccessService::class, 'cli'),
                ]
            ),
            new Service(
                identifier: ProjectCleanupExecutor::class,
                parameters: [
                    ProjectCleanupService::class,
                ]
            ),
            new Service(
                identifier: ApplicationValidator::class,
            ),
            new Service(
                identifier: CliCommandHandler::class,
                parameters: [
                    ContextService::class,
                    GenerateMigrationExecutor::class,
                    GenerateAuditActionLabelsExecutor::class,
                    GenerateJsIntegrityExecutor::class,
                    VersionAssetsExecutor::class,
                    GenerateValidationContractExecutor::class,
                    GenerateOpenApiExecutor::class,
                    MigrationsExecutor::class,
                    InitializeDatabaseExecutor::class,
                    BackupDatabaseExecutor::class,
                    RestoreDatabaseExecutor::class,
                    ProjectCleanupExecutor::class,
                    ProcessImagesExecutor::class,
                    CleanupImageVariantsExecutor::class,
                    AuditLogCleanupExecutor::class,
                    WorkerExecutor::class,
                    ValidateApplicationExecutor::class,
                ]
            ),
            new Service(
                identifier: ImageStorageService::class,
                parameters: [
                    IMAGE_STORAGE_DIR,
                    FileSystemAccessService::class,
                ]
            ),
            new Service(
                identifier: GdImageProcessor::class . '.png',
                class: GdImageProcessor::class,
                parameters: [ImageType::PNG],
            ),
            new Service(
                identifier: GdImageProcessor::class . '.jpeg',
                class: GdImageProcessor::class,
                parameters: [ImageType::JPEG],
            ),
            new Service(
                identifier: GdImageProcessor::class . '.avif',
                class: GdImageProcessor::class,
                parameters: [ImageType::AVIF],
            ),
            new Service(
                identifier: GdImageProcessor::class . '.webp',
                class: GdImageProcessor::class,
                parameters: [ImageType::WEBP],
            ),
            new Service(
                identifier: ImageTypeDetectionFacade::class,
                parameters: [
                    PngImageTypeDetector::class,
                    JpegImageTypeDetector::class,
                    AvifImageTypeDetector::class,
                    WebpImageTypeDetector::class,
                ]
            ),
            new Service(
                identifier: PngImageTypeDetector::class,
            ),
            new Service(
                identifier: JpegImageTypeDetector::class,
            ),
            new Service(
                identifier: AvifImageTypeDetector::class,
            ),
            new Service(
                identifier: WebpImageTypeDetector::class,
            ),
            new Service(
                identifier: ImageProcessorFacade::class,
                parameters: [
                    GdImageProcessor::class . '.png',
                    GdImageProcessor::class . '.jpeg',
                    GdImageProcessor::class . '.avif',
                    GdImageProcessor::class . '.webp',
                ]
            ),
            new Service(
                identifier: ImageUploadValidator::class,
            ),
            new Service(
                identifier: ImageQueryService::class,
                parameters: [
                    ImageEntityService::class,
                    UserService::class,
                    TagQueryService::class,
                    TagAssociationService::class,
                ]
            ),
            new Service(
                identifier: ImageReviewService::class,
                parameters: [
                    ImageEntityService::class,
                    ImageQueryService::class,
                    UserService::class,
                    LoggingService::class,
                    AuditLogService::class,
                    ImageFileCleanupService::class,
                ]
            ),
            new Service(
                class: ImageStorageService::class,
                name: 'thumb',
                parameters: [
                    'storagePath' => IMAGE_THUMB_DIR,
                    'fileSystemAccessService' => FileSystemAccessService::class,
                ]
            ),
            new Service(
                class: ImageStorageService::class,
                name: 'sample',
                parameters: [
                    'storagePath' => IMAGE_SAMPLE_DIR,
                    'fileSystemAccessService' => FileSystemAccessService::class,
                ]
            ),
            new Service(
                class: ImageStorageService::class,
                name: 'download',
                parameters: [
                    'storagePath' => IMAGE_DOWNLOAD_DIR,
                    'fileSystemAccessService' => FileSystemAccessService::class,
                ]
            ),
            new Service(
                identifier: ImageVariantGenerator::class,
                parameters: [
                    'thumbStorage' => Service::identifierFor(ImageStorageService::class, 'thumb'),
                    'sampleStorage' => Service::identifierFor(ImageStorageService::class, 'sample'),
                    'downloadStorage' => Service::identifierFor(ImageStorageService::class, 'download'),
                    'originalStoragePath' => IMAGE_STORAGE_DIR,
                ]
            ),
            new Service(
                identifier: ImageVariantCommitter::class,
                parameters: [
                    'thumbStorage' => Service::identifierFor(ImageStorageService::class, 'thumb'),
                    'sampleStorage' => Service::identifierFor(ImageStorageService::class, 'sample'),
                    'downloadStorage' => Service::identifierFor(ImageStorageService::class, 'download'),
                ]
            ),
            new Service(
                identifier: ImageOriginalCleanupService::class,
                parameters: [
                    'originalStoragePath' => IMAGE_STORAGE_DIR,
                ]
            ),
            new Service(
                identifier: ImageVariantCleanupService::class,
                parameters: [
                    'thumbStorage' => Service::identifierFor(ImageStorageService::class, 'thumb'),
                    'sampleStorage' => Service::identifierFor(ImageStorageService::class, 'sample'),
                    'downloadStorage' => Service::identifierFor(ImageStorageService::class, 'download'),
                ]
            ),
            new Service(
                identifier: ProcessImagesExecutor::class,
                parameters: [
                    ImageProcessingService::class,
                    IMAGE_PROCESSING_LOCK_FILE,
                    LoggingService::class,
                    Service::identifierFor(FileSystemAccessService::class, 'cli'),
                ]
            ),
            new Service(
                identifier: CleanupImageVariantsExecutor::class,
                parameters: [
                    ImageVariantCleanupService::class,
                    IMAGE_PROCESSING_LOCK_FILE,
                    LoggingService::class,
                    Service::identifierFor(FileSystemAccessService::class, 'cli'),
                ]
            ),
            new Service(
                identifier: WorkerExecutor::class,
                parameters: [
                    ImageProcessingService::class,
                    IMAGE_PROCESSING_LOCK_FILE,
                    LoggingService::class,
                    Service::identifierFor(FileSystemAccessService::class, 'cli'),
                    AuditLogCleanupScheduler::class,
                ]
            ),
            new Service(
                identifier: ExpenseCalculationEntityService::class,
            ),
            new Service(
                identifier: ExpenseTransactionEntityService::class,
            ),
            new Service(
                identifier: ExpenseRecurrenceService::class,
            ),
            new Service(
                identifier: ExpenseCalculatorService::class,
            ),
            new Service(
                identifier: ShareLinkEntityService::class,
            ),
            new Service(
                identifier: WebAuthnCredentialEntityService::class,
            ),
            new Service(
                identifier: WebAuthnCeremonyService::class,
            ),
            new Service(
                identifier: ReauthenticationService::class,
            ),
            new Service(
                identifier: WebAuthnLoginService::class,
            ),
            new Service(
                identifier: ShareLinkSignatureService::class,
            ),
            new Service(
                identifier: ExpenseCalculatorShareLinkPolicy::class,
            ),
            new Service(
                identifier: ShareLinkPageRegistry::class,
                parameters: [
                    ExpenseCalculatorShareLinkPolicy::class,
                ],
            ),
            new Service(
                identifier: ShareLinkService::class,
            ),
            new Service(
                identifier: ShareLinkAccessService::class,
            ),
            new Service(
                identifier: AuditLogService::class,
                parameters: [
                    PDO::class,
                    CaseConverter::class,
                    QueryBuilder::class,
                    EntityAttributeProcessor::class,
                ]
            ),
            new Service(
                identifier: AuditLogQueryService::class,
                parameters: [
                    PDO::class,
                    CaseConverter::class,
                    QueryBuilder::class,
                    EntityAttributeProcessor::class,
                    UserService::class,
                ]
            ),
            new Service(
                identifier: TagApprovalService::class,
                parameters: [
                    PDO::class,
                    CaseConverter::class,
                    QueryBuilder::class,
                    EntityAttributeProcessor::class,
                ]
            ),
            new Service(
                identifier: TagSuggestionService::class,
                parameters: [
                    PDO::class,
                    CaseConverter::class,
                    QueryBuilder::class,
                    EntityAttributeProcessor::class,
                    ImageEntityService::class,
                    TagService::class,
                    TagAssociationService::class,
                    TagApprovalService::class,
                    UserService::class,
                    AuditLogService::class,
                ]
            ),
        ];

        foreach ($services as $service) {
            $this->services[$service->getIdentifier()] = $service;
        }
    }

    public function getServiceByIdentifier(string $identifier): ?Service
    {
        return $this->services[$identifier] ?? null;
    }

    /**
     * @return array<string, Service>
     */
    public function getServices(): array
    {
        return $this->services;
    }

    /**
     * @return list<string>
     */
    public function getServiceIdentifiers(): array
    {
        return array_keys($this->services);
    }

    /**
     * @param Service $service
     * @param bool $replace Whether or not to replace existing service.
     *                      If this is false (default) and the service id already exists, an exception will be thrown.
     * @throws ServiceConflictException
     */
    public function addService(Service $service, bool $replace = false): void
    {
        if (!$replace && isset($this->services[$service->getIdentifier()])) {
            throw new ServiceConflictException(
                "Service {$service->getIdentifier()} is already set and service replacement is disabled."
            );
        }
        $this->services[$service->getIdentifier()] = $service;
    }
}

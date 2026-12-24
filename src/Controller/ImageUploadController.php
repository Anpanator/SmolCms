<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\ImageUploadRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Data\Upload\ImageUploadFailure;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Attribute\CorsEnabled;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Validation\ImageUploadValidator;

readonly class ImageUploadController
{
    public function __construct(
        private ImageUploadValidator     $imageUploadValidator,
        private ImageUploadService       $imageUploadService,
        private RequestIdentityService   $requestIdentityService,
        private RateLimitService         $rateLimitService,
        private GlobalSettingsService    $globalSettingsService,
    )
    {
    }

    #[CorsEnabled]
    public function optionsAction(EmptyRequest $request): Response
    {
        return new Response(
            status: HttpStatus::NO_CONTENT,
            headers: [HttpHeader::ALLOW->value => 'POST, OPTIONS'],
        );
    }

    #[CorsEnabled]
    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function postAction(ImageUploadRequest $request): Response
    {
        $user = $this->requestIdentityService->requireUserData();
        $retryAfter = $this->rateLimitService->consume(
            'upload:user:' . $user->id,
            $this->globalSettingsService->getRateLimitUploadMaxAttempts(),
            $this->globalSettingsService->getRateLimitWindowSeconds(),
            $this->globalSettingsService->getRateLimitUploadCooldownSeconds(),
            $user->id,
            'upload',
        );
        if ($retryAfter !== null) {
            return new Response(
                HttpStatus::TOO_MANY_REQUESTS,
                headers: [HttpHeader::RETRY_AFTER->value => (string)$retryAfter],
            );
        }

        $files = $this->imageUploadValidator->getUploadedFiles($request);
        if ($files === null) {
            return new Response(HttpStatus::BAD_REQUEST);
        }

        $result = $this->imageUploadService->uploadBatch($files, $user->id);
        if ($result->failure !== null) {
            return new Response(match ($result->failure) {
                ImageUploadFailure::INVALID_FILE => HttpStatus::BAD_REQUEST,
                ImageUploadFailure::DUPLICATE => HttpStatus::CONFLICT,
                ImageUploadFailure::TOO_LARGE => HttpStatus::PAYLOAD_TOO_LARGE,
                ImageUploadFailure::UNREADABLE => HttpStatus::INTERNAL_SERVER_ERROR,
            });
        }

        return new JsonResponse(
            ['message' => 'Image uploaded successfully.'],
            HttpStatus::CREATED
        );
    }
}

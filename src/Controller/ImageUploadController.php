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
use SmolCms\Service\Core\RateLimitPolicyService;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Validation\ImageUploadValidator;

readonly class ImageUploadController
{
    public function __construct(
        private ImageUploadValidator     $imageUploadValidator,
        private ImageUploadService       $imageUploadService,
        private RequestIdentityService   $requestIdentityService,
        private RateLimitPolicyService   $rateLimitPolicyService,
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
        $retryAfter = $this->rateLimitPolicyService->consumeUploadAttempt($user->id);
        if ($retryAfter !== null) {
            return RateLimitResponse::tooManyRequests($retryAfter);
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

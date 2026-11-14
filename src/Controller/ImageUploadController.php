<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\ImageUploadRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Attribute\CorsEnabled;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\Image\ImageTypeDetectionFacade;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Validation\ImageUploadValidator;

readonly class ImageUploadController
{
    public function __construct(
        private ImageUploadValidator     $imageUploadValidator,
        private ImageTypeDetectionFacade $imageTypeDetectionFacade,
        private ImageUploadService       $imageUploadService,
        private SessionService           $sessionService,
        private RateLimitService         $rateLimitService,
        private AuditLogService          $auditLogService,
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
        $user = $this->sessionService->getUserData();
        if ($user === null) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        $retryAfter = $this->rateLimitService->consume(
            'upload:user:' . $user->id,
            RATE_LIMIT_UPLOAD_MAX_ATTEMPTS,
            RATE_LIMIT_WINDOW_SECONDS,
            RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS,
        );
        if ($retryAfter !== null) {
            $this->auditLogService->record(
                $user->id,
                AuditActionType::RATE_LIMITED,
                'endpoint=upload;retry_after=' . $retryAfter,
            );
            return new Response(
                HttpStatus::TOO_MANY_REQUESTS,
                headers: [HttpHeader::RETRY_AFTER->value => (string)$retryAfter],
            );
        }

        $validationStatus = $this->imageUploadValidator->getStatus($request);
        if ($validationStatus !== HttpStatus::OK) {
            return new Response($validationStatus);
        }

        // Validate every file's readability, type, and uniqueness before storing any
        // of the batch. Each file is hashed from the temp file and loaded into memory
        // only once; the accumulated bytes stay within the per-request total budget.
        $uploads = [];
        $checksums = [];
        $totalBytes = 0;
        $maxTotalBytes = $this->imageUploadValidator->getMaxTotalBytes();
        foreach ($this->imageUploadValidator->getFiles($request) as $file) {
            $tmpPath = $file['tmp_name'];
            if (!is_file($tmpPath) || !is_readable($tmpPath)) {
                return new Response(HttpStatus::INTERNAL_SERVER_ERROR);
            }
            $checksum = hash_file('sha256', $tmpPath);
            if ($checksum === false) {
                return new Response(HttpStatus::INTERNAL_SERVER_ERROR);
            }

            if (isset($checksums[$checksum]) || $this->imageUploadService->hasDuplicateChecksum($checksum)) {
                return new Response(HttpStatus::CONFLICT);
            }
            $checksums[$checksum] = true;

            $fileContent = file_get_contents($tmpPath);
            if ($fileContent === false) {
                return new Response(HttpStatus::INTERNAL_SERVER_ERROR);
            }
            $totalBytes += strlen($fileContent);
            if ($totalBytes > $maxTotalBytes) {
                return new Response(HttpStatus::PAYLOAD_TOO_LARGE);
            }

            $imageType = $this->imageTypeDetectionFacade->getImageType($fileContent);
            if ($imageType === null) {
                return new Response(HttpStatus::BAD_REQUEST);
            }

            $uploads[] = ['content' => $fileContent, 'imageType' => $imageType];
        }

        foreach ($uploads as $upload) {
            $this->imageUploadService->upload($upload['content'], $upload['imageType']);
        }

        return new JsonResponse(
            ['message' => 'Image uploaded successfully.'],
            HttpStatus::CREATED
        );
    }
}

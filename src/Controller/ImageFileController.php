<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Request\ImageFileRequest;
use SmolCms\Data\Response\Response;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Image\ImagePathLayout;

/**
 * Serves protected image variants through internal-only nginx locations. Sample
 * and download files live below /private/; thumbnails remain in the existing
 * storage directory, but direct /public/img/thumb/ requests are denied by nginx
 * and every thumbnail response passes through this controller's policy checks.
 * On success the endpoints respond with X-Accel-Redirect and an empty body.
 */
readonly class ImageFileController
{
    /**
     * Stored image file names are `<sha-256 hex checksum>.<extension>`.
     * The extension list covers every image variant that can be served.
     */
    private const CONTENT_TYPES = [
        'avif' => 'image/avif',
        'webp' => 'image/webp',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
    ];

    public function __construct(
        private ImageEntityService      $imageEntityService,
        private ImageAccessPolicy       $imageAccessPolicy,
        private RequestIdentityService  $requestIdentityService,
        private FileSystemAccessService $fileSystemAccessService,
    )
    {
    }

    public function thumbAction(ImageFileRequest $request): Response
    {
        return $this->serveFile(
            $request->name,
            findEntities: $this->imageEntityService->findAllByThumbFilename(...),
            findVisibleEntity: $this->imageAccessPolicy->findVisibleThumb(...),
            baseDir: IMAGE_THUMB_DIR,
            internalLocation: '/internal/img/thumb/',
            asAttachment: false,
        );
    }

    public function sampleAction(ImageFileRequest $request): Response
    {
        return $this->serveFile(
            $request->name,
            findEntities: $this->imageEntityService->findAllBySampleFilename(...),
            findVisibleEntity: $this->imageAccessPolicy->findVisibleSampleForTagme(...),
            baseDir: IMAGE_SAMPLE_DIR,
            internalLocation: '/internal/img/sample/',
            asAttachment: false,
        );
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function downloadAction(ImageFileRequest $request): Response
    {
        return $this->serveFile(
            $request->name,
            findEntities: $this->imageEntityService->findAllByDownloadFilename(...),
            findVisibleEntity: $this->imageAccessPolicy->findVisibleDownload(...),
            baseDir: IMAGE_DOWNLOAD_DIR,
            internalLocation: '/internal/img/dl/',
            asAttachment: true,
        );
    }

    /**
     * @param callable(string): list<ImageEntity> $findEntities
     * @param callable(list<ImageEntity>, AccessLevel, ?int): ?ImageEntity $findVisibleEntity
     */
    private function serveFile(
        string   $name,
        callable $findEntities,
        callable $findVisibleEntity,
        string   $baseDir,
        string   $internalLocation,
        bool     $asAttachment,
    ): Response
    {
        $entities = $findEntities($name);
        if ($entities === []) {
            // Unknown name: reveal nothing about stored image names.
            return new Response(HttpStatus::NOT_FOUND);
        }

        $userData = $this->requestIdentityService->getUserData();
        $accessLevel = $userData?->accessLevel ?? AccessLevel::NOVICE;
        $entity = $findVisibleEntity($entities, $accessLevel, $userData?->id);
        if ($entity === null) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        $relativePath = ImagePathLayout::relativePathForFileName($name);
        $filePath = $baseDir . '/' . $relativePath;
        try {
            if (!$this->fileSystemAccessService->fileExists($filePath)) {
                return new Response(HttpStatus::NOT_FOUND);
            }
        } catch (FileAccessException) {
            // Missing subdirectories and paths outside the whitelist are both unavailable.
            return new Response(HttpStatus::NOT_FOUND);
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION) |> strtolower(...);
        $response = new Response(HttpStatus::OK);
        $response->addHeader(HttpHeader::X_ACCEL_REDIRECT->value, $internalLocation . $relativePath);
        $response->addHeader(HttpHeader::CONTENT_TYPE->value, self::CONTENT_TYPES[$extension]);
        if ($asAttachment) {
            $storedName = $entity->getDownloadFilename() ?? $name;
            $response->addHeader(
                HttpHeader::CONTENT_DISPOSITION->value,
                self::buildContentDisposition($storedName),
            );
        }
        return $response;
    }

    /**
     * Builds an RFC 6266 attachment header from the database-stored file name.
     * The ASCII fallback is sanitised; the extended parameter carries the
     * percent-encoded UTF-8 name.
     */
    private static function buildContentDisposition(string $fileName): string
    {
        $sanitized = preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName);
        if (!is_string($sanitized) || $sanitized === '') {
            $sanitized = 'download';
        }
        return sprintf(
            'attachment; filename="%s"; filename*=UTF-8\'\'%s',
            $sanitized,
            rawurlencode($fileName),
        );
    }
}

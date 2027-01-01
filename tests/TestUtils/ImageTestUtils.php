<?php
declare(strict_types=1);

namespace SmolCms\TestUtils;

use DateTime;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Upload\UploadedFile;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Image\ImagePathLayout;

/**
 * Shared helpers for image-related functional tests: creates image rows with
 * controlled data and writes/cleans dummy image files below the configured
 * image directories. For logging in users above NOVICE see LoginWithAccessLevel.
 */
final class ImageTestUtils
{
    /** @var array<string> All configured image base directories. */
    public const IMAGE_BASE_DIRS = [
        IMAGE_STORAGE_DIR,
        IMAGE_THUMB_DIR,
        IMAGE_SAMPLE_DIR,
        IMAGE_DOWNLOAD_DIR,
    ];

    private function __construct()
    {
    }

    /**
     * Creates and persists an image entity with a random, valid checksum and
     * freely configurable status, upload date and variant file names.
     */
    public static function createImageEntity(
        ImageEntityService $imageEntityService,
        int                $userId,
        ImageStatus        $status = ImageStatus::ACCEPTED,
        ?DateTime          $uploadDate = null,
        ?string            $checksum = null,
        ?string            $thumbFilename = null,
        ?string            $sampleFilename = null,
        ?string            $downloadFilename = null,
        ?DateTime          $deletedAt = null,
        ?ImageRating       $rating = null,
        ?int               $width = 100,
        ?int               $height = 50,
    ): ImageEntity
    {
        $entity = new ImageEntity(
            id: null,
            userId: $userId,
            uploadDate: $uploadDate ?? new DateTime(),
            status: $status,
            checksum: $checksum ?? self::randomChecksum(),
            originalExtension: 'jpeg',
            thumbFilename: $thumbFilename,
            sampleFilename: $sampleFilename,
            downloadFilename: $downloadFilename,
            width: $width,
            height: $height,
            format: 'jpeg',
            fileSize: 1234,
            deletedAt: $deletedAt,
            rating: $rating,
        );
        $imageEntityService->saveAsNew($entity);
        return $entity;
    }

    public static function randomChecksum(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function storedFileName(string $label, string $extension = 'jpeg'): string
    {
        return hash('sha256', $label . bin2hex(random_bytes(8))) . '.' . $extension;
    }

    /** Public static URL for a generated sharded thumbnail file. */
    public static function expectedThumbSrc(string $fileName): string
    {
        return '/public/img/thumb/' . substr($fileName, 0, 2) . '/' . $fileName;
    }

    /**
     * Absolute path of an image file with the given stored file name. Originals
     * are flat in IMAGE_STORAGE_DIR; generated variants use the sharded layout.
     */
    public static function imageFilePath(string $baseDir, string $fileName): string
    {
        $shardedPath = ImagePathLayout::relativePathForFileName($fileName);
        $relativePath = $baseDir === IMAGE_STORAGE_DIR ? $fileName : $shardedPath;
        return $baseDir . '/' . $relativePath;
    }

    /**
     * Writes a dummy image file below the given base directory.
     */
    public static function writeImageFile(string $baseDir, string $fileName, string $content = 'dummy-image-data'): void
    {
        $path = self::imageFilePath($baseDir, $fileName);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }

    /**
     * Writes every configured variant file of an image entity and returns the
     * paths written, in original, thumbnail, sample, and download order.
     *
     * @return list<string>
     */
    public static function writeImageFiles(
        ImageEntity $image,
        string      $content = 'dummy-image-data',
    ): array
    {
        $variants = [
            IMAGE_STORAGE_DIR => $image->getChecksum() . '.' . $image->getOriginalExtension(),
            IMAGE_THUMB_DIR => $image->getThumbFilename(),
            IMAGE_SAMPLE_DIR => $image->getSampleFilename(),
            IMAGE_DOWNLOAD_DIR => $image->getDownloadFilename(),
        ];
        $paths = [];
        foreach ($variants as $baseDir => $fileName) {
            if ($fileName === null) {
                continue;
            }
            self::writeImageFile($baseDir, $fileName, $content);
            $paths[] = self::imageFilePath($baseDir, $fileName);
        }

        return $paths;
    }

    /**
     * Creates an UploadedFile fixture pointing at a file under the shared test
     * fixture directory.
     */
    public static function createUploadedFile(string $clientName, string $fixtureFilename): UploadedFile
    {
        $path = ROOT_DIR . '/tests/TestUtils/TestFiles/' . $fixtureFilename;

        return new UploadedFile(
            clientName: $clientName,
            tempPath: $path,
            size: (int)filesize($path),
            errorCode: UPLOAD_ERR_OK,
        );
    }

    /**
     * Removes every non-hidden file and subdirectory from all configured image
     * directories. Hidden entries (e.g. .gitkeep) are preserved.
     */
    public static function cleanImageDirs(): void
    {
        foreach (self::IMAGE_BASE_DIRS as $baseDir) {
            FileSystemTestUtils::removeDirectoryContents($baseDir, preserveHidden: true);
        }
    }
}

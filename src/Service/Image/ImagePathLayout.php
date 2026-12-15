<?php
declare(strict_types=1);

namespace SmolCms\Service\Image;

use InvalidArgumentException;
use SmolCms\Data\Image\ImageType;

/**
 * Single source of truth for the on-disk image file naming contract:
 *
 * Every stored image file is named `<sha-256 hex checksum>.<extension>`. Original
 * uploads are flat in their base directory; generated variants are sharded under
 * a two-character subdirectory, `<base>/<c[0]><c[1]>/<checksum>.<extension>`.
 *
 * The checksum-based naming lets the worker locate database rows directly from
 * files in the flat original-upload directory.
 */
final class ImagePathLayout
{
    public const SUBDIR_PREFIX_LENGTH = 2;

    private function __construct()
    {
    }

    /**
     * Stored file name (basename) for the given content checksum and extension, e.g.
     * `ab89d3…c9.png`.
     */
    public static function fileName(string $checksum, string $extension): string
    {
        self::assertChecksum($checksum);
        self::assertExtension($extension);
        return $checksum . '.' . $extension;
    }

    /**
     * Path of a stored file relative to its base directory, e.g. `ab/ab89d3…c9.png`.
     */
    public static function relativePath(string $checksum, string $extension): string
    {
        $subdir = substr($checksum, 0, self::SUBDIR_PREFIX_LENGTH);
        return $subdir . '/' . self::fileName($checksum, $extension);
    }

    /** Original uploads are stored flat; generated variants remain sharded. */
    public static function originalRelativePath(string $checksum, string $extension): string
    {
        return self::fileName($checksum, $extension);
    }

    /**
     * Path of a stored file relative to its base directory, derived from the full
     * stored file name (e.g. `ab89d3…c9.png` → `ab/ab89d3…c9.png`).
     *
     * Use this variant when only the complete file name is known (e.g. a file name
     * recorded in the database); it must still be a plain `checksum.extension` basename.
     */
    public static function relativePathForFileName(string $fileName): string
    {
        if (str_contains($fileName, '/') || str_contains($fileName, '\\')) {
            throw new InvalidArgumentException('File name must be a basename without path separators.');
        }
        if (preg_match('/\A[0-9a-f]{64}\.([a-z]+)\z/', $fileName, $matches) !== 1
            || ImageType::tryFrom($matches[1]) === null
        ) {
            throw new InvalidArgumentException(
                'File name must be a stored image name with a 64-character lowercase SHA-256 checksum '
                . 'and a supported extension.'
            );
        }
        $subdir = substr($fileName, 0, self::SUBDIR_PREFIX_LENGTH);
        return $subdir . '/' . $fileName;
    }

    /**
     * Whether the basename follows the stored image naming contract:
     * `<sha-256 hex checksum>.<supported extension>`.
     */
    public static function isStoredFileName(string $fileName): bool
    {
        if (preg_match('/\A[0-9a-f]{64}\.([a-z]+)\z/', $fileName, $matches) !== 1) {
            return false;
        }
        return ImageType::tryFrom($matches[1]) !== null;
    }

    /**
     * Whether the basename is a temporary variant file written by
     * ImageStorageService::storeTemporaryBytes(): `<stored file name>.tmp-<token>`.
     */
    public static function isTemporaryFileName(string $fileName): bool
    {
        if (preg_match('/\A[0-9a-f]{64}\.([a-z]+)\.tmp-[a-zA-Z0-9]{1,32}\z/', $fileName, $matches) !== 1) {
            return false;
        }
        return ImageType::tryFrom($matches[1]) !== null;
    }

    private static function assertChecksum(string $checksum): void
    {
        if (strlen($checksum) < self::SUBDIR_PREFIX_LENGTH) {
            throw new InvalidArgumentException(
                'Checksum must be at least ' . self::SUBDIR_PREFIX_LENGTH . ' characters long.'
            );
        }
    }

    private static function assertExtension(string $extension): void
    {
        if ($extension === '') {
            throw new InvalidArgumentException('Extension must not be empty.');
        }
    }
}

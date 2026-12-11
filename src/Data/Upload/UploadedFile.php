<?php
declare(strict_types=1);

namespace SmolCms\Data\Upload;

/**
 * One file of a multipart upload, decoupled from PHP's column-oriented
 * `$_FILES` layout and from the HTTP request. CLI, worker, and test callers can
 * build the same value object and feed the upload pipeline directly.
 */
readonly class UploadedFile
{
    public function __construct(
        public string $clientName,
        public string $tempPath,
        public ?int   $size,
        public ?int   $errorCode,
    ) {
    }

    /**
     * Maps one normalized upload entry. Returns null when the entry has no
     * SAPI-provided name or temporary path; the validator reports BAD_REQUEST
     * for that structure.
     */
    public static function fromArray(mixed $file): ?self
    {
        if (!is_array($file)) {
            return null;
        }

        $clientName = $file['name'] ?? null;
        $tempPath = $file['tmp_name'] ?? null;
        if (!is_string($clientName) || !is_string($tempPath)) {
            return null;
        }

        $size = $file['size'] ?? null;
        $errorCode = $file['error'] ?? null;

        return new self(
            clientName: $clientName,
            tempPath: $tempPath,
            size: is_int($size) ? $size : null,
            errorCode: is_int($errorCode) ? $errorCode : null,
        );
    }
}

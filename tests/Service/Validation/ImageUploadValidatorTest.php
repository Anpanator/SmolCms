<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Validation;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\ImageUploadRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Upload\UploadedFile;
use SmolCms\Service\Image\ImageDimensions;
use SmolCms\Service\Validation\ImageUploadValidator;
use SmolCms\TestUtils\SimpleTestCase;

class ImageUploadValidatorTest extends SimpleTestCase
{
    private const string VALID_IMAGE_PATH = ROOT_DIR . '/tests/TestUtils/TestFiles/image.png';

    private ImageUploadValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new ImageUploadValidator();
    }

    public static function uploadErrorStatusProvider(): array
    {
        return [
            // Note: UPLOAD_ERR_OK cannot be mapped to OK here — the final is_uploaded_file()
            // check rejects non-SAPI uploads (see testGetStatus_nonUploadPath_returnsBadRequest).
            'ini size' => [UPLOAD_ERR_INI_SIZE, HttpStatus::PAYLOAD_TOO_LARGE],
            'form size' => [UPLOAD_ERR_FORM_SIZE, HttpStatus::PAYLOAD_TOO_LARGE],
            'no file' => [UPLOAD_ERR_NO_FILE, HttpStatus::BAD_REQUEST],
            'partial' => [UPLOAD_ERR_PARTIAL, HttpStatus::BAD_REQUEST],
            'no tmp dir' => [UPLOAD_ERR_NO_TMP_DIR, HttpStatus::INTERNAL_SERVER_ERROR],
            'cant write' => [UPLOAD_ERR_CANT_WRITE, HttpStatus::INTERNAL_SERVER_ERROR],
            'extension' => [UPLOAD_ERR_EXTENSION, HttpStatus::INTERNAL_SERVER_ERROR],
            'unknown error code' => [999, HttpStatus::BAD_REQUEST],
        ];
    }

    #[DataProvider('uploadErrorStatusProvider')]
    public function testGetStatus_mapsUploadErrorToSpecificStatus(int $uploadError, HttpStatus $expected): void
    {
        $request = $this->createUploadRequest(['error' => $uploadError]);
        $this->assertEquals($expected, $this->validator->getStatus($request));
    }

    public function testGetStatus_noFiles_returnsBadRequest(): void
    {
        $request = new Request(
            url: $this->createUploadUrl(),
            method: HttpMethod::POST,
            files: null,
        );
        $this->assertEquals(HttpStatus::BAD_REQUEST, $this->validator->getStatus($request));
    }

    public function testGetStatus_missingImageField_returnsBadRequest(): void
    {
        $request = new Request(
            url: $this->createUploadUrl(),
            method: HttpMethod::POST,
            files: ['other' => ['name' => 'x', 'tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK]],
        );
        $this->assertEquals(HttpStatus::BAD_REQUEST, $this->validator->getStatus($request));
    }

    public function testGetStatus_moreThanTenImages_returnsBadRequest(): void
    {
        $request = new Request(
            url: $this->createUploadUrl(),
            method: HttpMethod::POST,
            files: [
                'image' => [
                    'name' => array_fill(0, 11, 'test.jpg'),
                    'tmp_name' => array_fill(0, 11, '/tmp/phpupload'),
                    'error' => array_fill(0, 11, UPLOAD_ERR_OK),
                ],
            ],
        );

        $this->assertEquals(HttpStatus::BAD_REQUEST, $this->validator->getStatus($request));
    }

    public static function totalSizeProvider(): array
    {
        return [
            'single file over budget' => [[101], HttpStatus::PAYLOAD_TOO_LARGE],
            'sum over budget while every file fits' => [[60, 60], HttpStatus::PAYLOAD_TOO_LARGE],
            'exactly at budget' => [[60, 40], HttpStatus::OK],
            'below budget' => [[20, 30], HttpStatus::OK],
        ];
    }

    /**
     * @param list<int> $sizes
     */
    #[DataProvider('totalSizeProvider')]
    public function testGetStatus_enforcesThePerRequestTotalByteBudget(array $sizes, HttpStatus $expected): void
    {
        $this->validator = new ImageUploadValidatorWithPredicate(
            static fn(string $path): bool => $path === self::VALID_IMAGE_PATH,
            maxTotalBytes: 100,
        );

        self::assertSame($expected, $this->validator->getStatus($this->createSizedUploadRequest($sizes)));
    }

    public function testGetMaxTotalBytesUsesTheConfiguredDefault(): void
    {
        self::assertSame(IMAGE_UPLOAD_MAX_TOTAL_BYTES, $this->validator->getMaxTotalBytes());
        self::assertSame(100 * 1024 * 1024, IMAGE_UPLOAD_MAX_TOTAL_BYTES);
    }

    public function testGetStatus_validSingleUpload_returnsOk(): void
    {
        $checkedPaths = [];
        $this->validator = new ImageUploadValidatorWithPredicate(
            static function (string $path) use (&$checkedPaths): bool {
                $checkedPaths[] = $path;
                return $path === self::VALID_IMAGE_PATH;
            },
        );
        $request = $this->createUploadRequest(['tmp_name' => self::VALID_IMAGE_PATH]);

        self::assertSame(HttpStatus::OK, $this->validator->getStatus($request));
        self::assertSame([self::VALID_IMAGE_PATH], $checkedPaths);
    }

    public function testGetStatus_oversizedDecodedImage_returnsBadRequestBeforeDecode(): void
    {
        $image = imagecreatetruecolor(ImageDimensions::MAX_DIMENSION + 1, 1);
        $path = tempnam(ROOT_DIR . '/private/upload', 'oversized-image-');
        self::assertIsString($path);
        try {
            self::assertTrue(imagepng($image, $path));
            $this->validator = new ImageUploadValidatorWithPredicate(
                static fn(string $checkedPath): bool => $checkedPath === $path,
            );

            $status = $this->validator->getStatus($this->createUploadRequest(['tmp_name' => $path]));

            self::assertSame(HttpStatus::BAD_REQUEST, $status);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testGetStatusAndGetFiles_acceptImageUploadRequest(): void
    {
        $this->validator = new ImageUploadValidatorWithPredicate(
            static fn(string $path): bool => $path === self::VALID_IMAGE_PATH,
        );
        $rawRequest = $this->createUploadRequest(['tmp_name' => self::VALID_IMAGE_PATH]);
        $files = $rawRequest->files;
        self::assertNotNull($files);
        $request = new ImageUploadRequest(rawRequest: $rawRequest, files: $files);

        self::assertSame([$files['image']], $this->validator->getFiles($request));
        self::assertSame(HttpStatus::OK, $this->validator->getStatus($request));
    }

    public function testGetUploadedFiles_mapsNormalizedRequestEntries(): void
    {
        $request = $this->createUploadRequest([
            'tmp_name' => self::VALID_IMAGE_PATH,
            'size' => 123,
        ]);

        $files = $this->validator->getUploadedFiles($request);

        self::assertNotNull($files);
        self::assertCount(1, $files);
        self::assertSame('test.jpg', $files[0]->clientName);
        self::assertSame(self::VALID_IMAGE_PATH, $files[0]->tempPath);
        self::assertSame(123, $files[0]->size);
        self::assertSame(UPLOAD_ERR_OK, $files[0]->errorCode);
    }

    public function testGetUploadedFiles_returnsNullWhenATemporaryPathIsMissing(): void
    {
        $request = new Request(
            url: $this->createUploadUrl(),
            method: HttpMethod::POST,
            files: ['image' => ['name' => 'test.jpg', 'error' => UPLOAD_ERR_OK]],
        );

        self::assertNull($this->validator->getUploadedFiles($request));
    }

    public function testGetStatusForFiles_validatesAlreadyMappedUploadsAtTheServiceBoundary(): void
    {
        $this->validator = new ImageUploadValidatorWithPredicate(
            static fn(string $path): bool => $path === self::VALID_IMAGE_PATH,
        );

        self::assertSame(HttpStatus::OK, $this->validator->getStatusForFiles([
            new UploadedFile('test.png', self::VALID_IMAGE_PATH, 100, UPLOAD_ERR_OK),
        ]));
        self::assertSame(HttpStatus::BAD_REQUEST, $this->validator->getStatusForFiles([
            new UploadedFile('test.png', self::VALID_IMAGE_PATH, 100, UPLOAD_ERR_PARTIAL),
        ]));
    }

    public function testGetStatus_validMultipleUploads_returnsOk(): void
    {
        $this->validator = new ImageUploadValidatorWithPredicate(
            static fn(string $path): bool => $path === self::VALID_IMAGE_PATH,
        );
        $request = new Request(
            url: $this->createUploadUrl(),
            method: HttpMethod::POST,
            files: [
                'image' => [
                    'name' => ['first' => 'first.png', 'second' => 'second.png'],
                    'tmp_name' => [
                        'first' => self::VALID_IMAGE_PATH,
                        'second' => self::VALID_IMAGE_PATH,
                    ],
                    'error' => ['first' => UPLOAD_ERR_OK, 'second' => UPLOAD_ERR_OK],
                ],
            ],
        );

        self::assertSame(HttpStatus::OK, $this->validator->getStatus($request));
    }

    public function testGetStatus_acceptsTheTenFileBoundary(): void
    {
        $this->validator = new ImageUploadValidatorWithPredicate(
            static fn(string $path): bool => $path === self::VALID_IMAGE_PATH,
        );
        $keys = range(0, 9);
        $request = new Request(
            url: $this->createUploadUrl(),
            method: HttpMethod::POST,
            files: [
                'image' => [
                    'name' => array_fill_keys($keys, 'test.png'),
                    'tmp_name' => array_fill_keys($keys, self::VALID_IMAGE_PATH),
                    'error' => array_fill_keys($keys, UPLOAD_ERR_OK),
                ],
            ],
        );

        self::assertSame(HttpStatus::OK, $this->validator->getStatus($request));
    }

    public function testGetStatus_mismatchedMultipleUploadColumnKeys_returnsBadRequest(): void
    {
        $this->validator = new ImageUploadValidatorWithPredicate(
            static fn(string $path): bool => $path === self::VALID_IMAGE_PATH,
        );
        $request = new Request(
            url: $this->createUploadUrl(),
            method: HttpMethod::POST,
            files: [
                'image' => [
                    'name' => ['first' => 'first.png', 'second' => 'second.png'],
                    'tmp_name' => ['first' => self::VALID_IMAGE_PATH, 'third' => self::VALID_IMAGE_PATH],
                    'error' => ['first' => UPLOAD_ERR_OK, 'second' => UPLOAD_ERR_OK],
                ],
            ],
        );

        self::assertSame(HttpStatus::BAD_REQUEST, $this->validator->getStatus($request));
    }

    public static function malformedFileProvider(): array
    {
        return [
            'not an array' => ['not-an-array'],
            'missing tmp_name' => [(['name' => 'test.jpg', 'error' => UPLOAD_ERR_OK])],
            'missing name' => [(['tmp_name' => '/tmp/whatever', 'error' => UPLOAD_ERR_OK])],
        ];
    }

    #[DataProvider('malformedFileProvider')]
    public function testGetStatus_malformedFileEntry_returnsBadRequest(array|string $file): void
    {
        $request = new Request(
            url: $this->createUploadUrl(),
            method: HttpMethod::POST,
            files: ['image' => $file],
        );
        $this->assertEquals(HttpStatus::BAD_REQUEST, $this->validator->getStatus($request));
    }

    public function testGetStatus_nonUploadPath_returnsBadRequest(): void
    {
        // Outside a real SAPI upload, is_uploaded_file() rejects regular paths
        $request = $this->createUploadRequest(['tmp_name' => __FILE__]);
        $this->assertEquals(HttpStatus::BAD_REQUEST, $this->validator->getStatus($request));
    }

    public function testValidate_returnsTrueOnlyForOkStatus(): void
    {
        $okRequest = $this->createUploadRequest(['error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__]);
        self::assertFalse($this->validator->validate($okRequest));
        // validate() delegates to getStatus(): an oversized upload cannot become valid
        $sizeRequest = $this->createUploadRequest(['error' => UPLOAD_ERR_INI_SIZE]);
        self::assertFalse($this->validator->validate($sizeRequest));
    }

    private function createUploadUrl(): Url
    {
        return new Url(protocol: 'https', host: 'localhost', path: '/upload-image');
    }

    private function createUploadRequest(array|null $fileData): Request
    {
        $file = $fileData === null ? null : array_merge(
            ['name' => 'test.jpg', 'tmp_name' => '/tmp/phpupload', 'error' => UPLOAD_ERR_OK],
            $fileData,
        );
        return new Request(
            url: $this->createUploadUrl(),
            method: HttpMethod::POST,
            files: $file === null ? null : ['image' => $file],
        );
    }

    /** @param list<int> $sizes */
    private function createSizedUploadRequest(array $sizes): Request
    {
        return new Request(
            url: $this->createUploadUrl(),
            method: HttpMethod::POST,
            files: [
                'image' => [
                    'name' => count($sizes) |> array_fill(0, ?, 'test.png'),
                    'tmp_name' => count($sizes) |> array_fill(0, ?, self::VALID_IMAGE_PATH),
                    'size' => $sizes,
                    'error' => count($sizes) |> array_fill(0, ?, UPLOAD_ERR_OK),
                ],
            ],
        );
    }
}

final readonly class ImageUploadValidatorWithPredicate extends ImageUploadValidator
{
    public function __construct(
        private Closure $predicate,
        private int $maxTotalBytes = PHP_INT_MAX,
    ) {
    }

    protected function isUploadedFile(string $path): bool
    {
        return ($this->predicate)($path);
    }

    public function getMaxTotalBytes(): int
    {
        return $this->maxTotalBytes;
    }
}

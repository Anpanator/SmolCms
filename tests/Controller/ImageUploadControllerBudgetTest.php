<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use SmolCms\Controller\ImageUploadController;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\ImageUploadRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageTypeDetectionFacade;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Validation\ImageUploadValidator;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageUploadControllerBudgetTest extends SimpleTestCase
{
    #[StubAttribute(ImageUploadValidator::class)]
    private ImageUploadValidator|Stub $imageUploadValidator;

    #[Mock(ImageTypeDetectionFacade::class)]
    private ImageTypeDetectionFacade|MockObject $imageTypeDetectionFacade;

    #[Mock(ImageUploadService::class)]
    private ImageUploadService|MockObject $imageUploadService;

    #[StubAttribute(RateLimitService::class)]
    private RateLimitService|Stub $rateLimitService;

    private ImageUploadController $controller;

    private RequestIdentityService $requestIdentityService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requestIdentityService = new RequestIdentityService(new ContextService());
        $this->requestIdentityService->setSessionUser(new SessionUserData(1, 'Upload Test User'));
        $this->rateLimitService->method('consume')->willReturn(null);
        $this->controller = $this->createController(
            new FileSystemAccessService(ROOT_DIR . '/tests/TestUtils/TestFiles'),
        );
    }

    private function createController(FileSystemAccessService $fileSystemAccessService): ImageUploadController
    {
        return new ImageUploadController(
            $this->imageUploadValidator,
            $this->imageTypeDetectionFacade,
            $this->imageUploadService,
            $this->requestIdentityService,
            $this->rateLimitService,
            $fileSystemAccessService,
        );
    }

    public static function budgetProvider(): array
    {
        return [
            'actual bytes exceed one-byte budget' => [1, HttpStatus::PAYLOAD_TOO_LARGE],
            'actual bytes fit large budget' => [PHP_INT_MAX, HttpStatus::CREATED],
        ];
    }

    #[DataProvider('budgetProvider')]
    public function testPostActionEnforcesTheActualByteBudget(int $budget, HttpStatus $expected): void
    {
        $tmpPath = ROOT_DIR . '/tests/TestUtils/TestFiles/image.jpg';
        self::assertGreaterThan(1, filesize($tmpPath));
        $file = [
            'name' => 'test.jpg',
            'tmp_name' => $tmpPath,
            'size' => 1,
            'type' => 'image/jpeg',
            'error' => UPLOAD_ERR_OK,
        ];
        $rawRequest = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/upload-image'),
            method: HttpMethod::POST,
            files: ['image' => $file],
        );
        $request = new ImageUploadRequest($rawRequest, $rawRequest->files);

        $this->imageUploadValidator->method('getStatus')->willReturn(HttpStatus::OK);
        $this->imageUploadValidator->method('getFiles')->willReturn([$file]);
        $this->imageUploadValidator->method('getMaxTotalBytes')->willReturn($budget);
        $this->imageUploadService->method('hasDuplicateChecksum')->willReturn(false);

        if ($expected === HttpStatus::PAYLOAD_TOO_LARGE) {
            $this->imageTypeDetectionFacade->expects(self::never())->method('getImageType');
            $this->imageUploadService->expects(self::never())->method('upload');
        } else {
            $this->imageTypeDetectionFacade->expects(self::once())
                ->method('getImageType')
                ->willReturn(ImageType::JPEG);
            $this->imageUploadService->expects(self::once())->method('upload');
        }

        $response = $this->controller->postAction($request);

        self::assertSame($expected, $response->getStatus());
    }

    public function testPostActionReturnsServerErrorWhenTheFileCannotBeHashed(): void
    {
        $missingPath = ROOT_DIR . '/tests/TestUtils/TestFiles/does-not-exist.jpg';
        $file = [
            'name' => 'test.jpg',
            'tmp_name' => $missingPath,
            'size' => 1,
            'type' => 'image/jpeg',
            'error' => UPLOAD_ERR_OK,
        ];
        $rawRequest = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/upload-image'),
            method: HttpMethod::POST,
            files: ['image' => $file],
        );

        $this->imageUploadValidator->method('getStatus')->willReturn(HttpStatus::OK);
        $this->imageUploadValidator->method('getFiles')->willReturn([$file]);
        $this->imageUploadValidator->method('getMaxTotalBytes')->willReturn(IMAGE_UPLOAD_MAX_TOTAL_BYTES);
        $this->imageUploadService->expects(self::never())->method('hasDuplicateChecksum');
        $this->imageTypeDetectionFacade->expects(self::never())->method('getImageType');

        $response = $this->controller->postAction(
            new ImageUploadRequest($rawRequest, $rawRequest->files)
        );

        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
    }

    public function testPostActionReturnsServerErrorWhenTheFileIsOutsideTheWhitelist(): void
    {
        $tmpPath = ROOT_DIR . '/tests/TestUtils/TestFiles/image.jpg';
        self::assertFileExists($tmpPath);
        $file = [
            'name' => 'test.jpg',
            'tmp_name' => $tmpPath,
            'size' => 1,
            'type' => 'image/jpeg',
            'error' => UPLOAD_ERR_OK,
        ];
        $rawRequest = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/upload-image'),
            method: HttpMethod::POST,
            files: ['image' => $file],
        );

        $this->imageUploadValidator->method('getStatus')->willReturn(HttpStatus::OK);
        $this->imageUploadValidator->method('getFiles')->willReturn([$file]);
        $this->imageUploadValidator->method('getMaxTotalBytes')->willReturn(IMAGE_UPLOAD_MAX_TOTAL_BYTES);
        $this->imageUploadService->expects(self::never())->method('hasDuplicateChecksum');
        $this->imageTypeDetectionFacade->expects(self::never())->method('getImageType');

        $response = $this->createController(
            new FileSystemAccessService(ROOT_DIR . '/private/upload'),
        )->postAction(new ImageUploadRequest($rawRequest, $rawRequest->files));

        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
    }
}

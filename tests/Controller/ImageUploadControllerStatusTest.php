<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use SmolCms\Controller\ImageUploadController;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\ImageUploadRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Upload\ImageUploadFailure;
use SmolCms\Data\Upload\ImageUploadResult;
use SmolCms\Data\Upload\UploadedFile;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\RateLimitPolicyService;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Validation\ImageUploadValidator;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageUploadControllerStatusTest extends SimpleTestCase
{
    #[StubAttribute(ImageUploadValidator::class)]
    private ImageUploadValidator|Stub $imageUploadValidator;

    #[Mock(ImageUploadService::class)]
    private ImageUploadService|MockObject $imageUploadService;

    #[StubAttribute(RateLimitPolicyService::class)]
    private RateLimitPolicyService|Stub $rateLimitPolicyService;

    private ImageUploadController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $requestIdentityService = new RequestIdentityService(new ContextService());
        $requestIdentityService->setSessionUser(new SessionUserData(1, 'Upload Test User'));
        $this->rateLimitPolicyService->method('consumeUploadAttempt')->willReturn(null);
        $this->controller = new ImageUploadController(
            $this->imageUploadValidator,
            $this->imageUploadService,
            $requestIdentityService,
            $this->rateLimitPolicyService,
        );
    }

    public static function uploadFailureProvider(): array
    {
        return [
            'invalid file' => [ImageUploadFailure::INVALID_FILE, HttpStatus::BAD_REQUEST],
            'duplicate' => [ImageUploadFailure::DUPLICATE, HttpStatus::CONFLICT],
            'too large' => [ImageUploadFailure::TOO_LARGE, HttpStatus::PAYLOAD_TOO_LARGE],
            'unreadable' => [ImageUploadFailure::UNREADABLE, HttpStatus::INTERNAL_SERVER_ERROR],
        ];
    }

    #[DataProvider('uploadFailureProvider')]
    public function testPostActionMapsTheServiceFailureToTheHttpStatus(
        ImageUploadFailure $failure,
        HttpStatus $expected,
    ): void {
        $file = new UploadedFile('test.jpg', '/tmp/phpupload', 1, UPLOAD_ERR_OK);
        $this->imageUploadValidator->method('getUploadedFiles')->willReturn([$file]);
        $this->imageUploadService->expects(self::once())
            ->method('uploadBatch')
            ->with([$file], 1)
            ->willReturn(ImageUploadResult::failed($failure));

        $response = $this->controller->postAction($this->createRequest());

        self::assertSame($expected, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testPostActionReturnsCreatedForASuccessfulBatch(): void
    {
        $file = new UploadedFile('test.jpg', '/tmp/phpupload', 1, UPLOAD_ERR_OK);
        $this->imageUploadValidator->method('getUploadedFiles')->willReturn([$file]);
        $this->imageUploadService->expects(self::once())
            ->method('uploadBatch')
            ->with([$file], 1)
            ->willReturn(ImageUploadResult::uploaded([]));

        $response = $this->controller->postAction($this->createRequest());

        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        self::assertSame(
            ['message' => 'Image uploaded successfully.'],
            json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR),
        );
    }

    public function testPostActionReturnsBadRequestWhenTheRequestFilesCannotBeMapped(): void
    {
        $this->imageUploadValidator->method('getUploadedFiles')->willReturn(null);
        $this->imageUploadService->expects(self::never())->method('uploadBatch');

        $response = $this->controller->postAction($this->createRequest());

        self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
    }

    private function createRequest(): ImageUploadRequest
    {
        $rawRequest = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/upload-image'),
            method: HttpMethod::POST,
            files: [],
        );

        return new ImageUploadRequest($rawRequest, files: []);
    }
}

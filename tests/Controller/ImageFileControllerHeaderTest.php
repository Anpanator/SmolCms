<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use SmolCms\Controller\ImageFileController;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Request\ImageFileRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Image\ImageTagMutationPolicy;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageFileControllerHeaderTest extends SimpleTestCase
{
    private const string REQUEST_FILE_NAME = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpeg';

    #[StubAttribute(ImageEntityService::class)]
    private ImageEntityService|Stub $imageEntityService;

    #[StubAttribute(FileSystemAccessService::class)]
    private FileSystemAccessService|Stub $fileSystemAccessService;

    #[StubAttribute(TagAssociationService::class)]
    private TagAssociationService|Stub $tagAssociationService;

    private RequestIdentityService $requestIdentityService;

    private ImageFileController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requestIdentityService = new RequestIdentityService(new ContextService());
        $this->controller = new ImageFileController(
            $this->imageEntityService,
            new ImageAccessPolicy(
                $this->imageEntityService,
                $this->tagAssociationService,
                new ImageTagMutationPolicy(),
            ),
            $this->requestIdentityService,
            $this->fileSystemAccessService,
        );
    }

    public static function storedNameProvider(): array
    {
        return [
            'quote and control characters' => ["evil \"name\"\r\n.jpeg", 'evil__name___.jpeg'],
            'non-ascii characters' => ['naïve photo.jpeg', 'na__ve_photo.jpeg'],
            'spaces and colon' => ['my file: final.jpeg', 'my_file__final.jpeg'],
        ];
    }

    #[DataProvider('storedNameProvider')]
    public function testDownloadUsesSanitisedDatabaseNameAndExtendedParameter(
        string $storedName,
        string $expectedSanitisedName,
    ): void {
        $entity = $this->createAcceptedImage($storedName);
        $this->imageEntityService->method('findAllByDownloadFilename')->willReturn([$entity]);
        $this->fileSystemAccessService->method('fileExists')->willReturn(true);
        $this->requestIdentityService->setSessionUser(
            new SessionUserData(1, 'Downloader', AccessLevel::NOVICE),
        );

        $response = $this->controller->downloadAction($this->createRequest(self::REQUEST_FILE_NAME));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(
            sprintf(
                'attachment; filename="%s"; filename*=UTF-8\'\'%s',
                $expectedSanitisedName,
                rawurlencode($storedName),
            ),
            $response->getHeaders()[HttpHeader::CONTENT_DISPOSITION->value],
        );
    }

    private function createAcceptedImage(string $downloadFilename): ImageEntity
    {
        return new ImageEntity(
            id: 7,
            userId: 2,
            uploadDate: new DateTime(),
            status: ImageStatus::ACCEPTED,
            checksum: str_repeat('a', 64),
            originalExtension: 'jpeg',
            downloadFilename: $downloadFilename,
        );
    }

    private function createRequest(string $name): ImageFileRequest
    {
        $rawRequest = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/download'),
            method: HttpMethod::GET,
            getParams: ['name' => $name],
        );
        return new ImageFileRequest($rawRequest, $name);
    }
}

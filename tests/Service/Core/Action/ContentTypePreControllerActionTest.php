<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Action;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Action\ContentTypePreControllerAction;
use SmolCms\TestUtils\SimpleTestCase;

class ContentTypePreControllerActionTest extends SimpleTestCase
{
    private ContentTypePreControllerAction $action;

    protected function setUp(): void
    {
        parent::setUp();
        $this->action = new ContentTypePreControllerAction();
    }

    public function testAppliesOnlyToRequestBodyOnApiRoutes(): void
    {
        self::assertTrue($this->action->appliesTo(
            $this->createRequest('/api/tags', 'application/json', bodyPresent: true),
            $this,
            'process',
        ));
        self::assertFalse($this->action->appliesTo(
            $this->createRequest('/api/tags', 'application/json', bodyPresent: false),
            $this,
            'process',
        ));
        self::assertFalse($this->action->appliesTo(
            $this->createRequest('/upload-image', 'multipart/form-data', bodyPresent: true),
            $this,
            'process',
        ));
    }

    public function testRejectsTextPlainBodyOnApiRoute(): void
    {
        $request = $this->createRequest('/api/tags', 'text/plain', bodyPresent: true);
        $handlerArguments = [];

        $response = $this->action->process($request, $this, 'process', $handlerArguments);

        self::assertNotNull($response);
        self::assertSame(HttpStatus::UNSUPPORTED_MEDIA_TYPE, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testRejectsMissingContentTypeForBodyOnApiRoute(): void
    {
        $request = $this->createRequest('/api/tags', null, bodyPresent: true);
        $handlerArguments = [];

        $response = $this->action->process($request, $this, 'process', $handlerArguments);

        self::assertNotNull($response);
        self::assertSame(HttpStatus::UNSUPPORTED_MEDIA_TYPE, $response->getStatus());
    }

    public function testAllowsJsonBodyOnApiRoute(): void
    {
        foreach (['application/json', 'application/json; charset=UTF-8', 'application/ld+json'] as $contentType) {
            $request = $this->createRequest('/api/tags', $contentType, bodyPresent: true);
            $handlerArguments = [];

            self::assertNull($this->action->process($request, $this, 'process', $handlerArguments));
        }
    }

    public function testAllowsEmptyBodiesAndMultipartUploads(): void
    {
        $handlerArguments = [];
        $emptyJsonHeader = $this->createRequest('/api/tags', null, bodyPresent: false);
        self::assertNull($this->action->process($emptyJsonHeader, $this, 'process', $handlerArguments));

        $emptyTextPlain = $this->createRequest('/api/tags', 'text/plain', bodyPresent: false);
        self::assertNull($this->action->process($emptyTextPlain, $this, 'process', $handlerArguments));

        $multipartUpload = $this->createRequest('/upload-image', 'multipart/form-data; boundary=abc', bodyPresent: true);
        self::assertNull($this->action->process($multipartUpload, $this, 'process', $handlerArguments));

        $formLogin = $this->createRequest('/login', 'application/x-www-form-urlencoded', bodyPresent: true);
        self::assertNull($this->action->process($formLogin, $this, 'process', $handlerArguments));
    }

    private function createRequest(string $path, ?string $contentType, bool $bodyPresent): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: HttpMethod::POST,
            contentType: $contentType,
            bodyPresent: $bodyPresent,
        );
    }
}

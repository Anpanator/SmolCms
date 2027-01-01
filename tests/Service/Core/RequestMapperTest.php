<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use RuntimeException;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\Attribute\FromBody;
use SmolCms\Data\Request\Attribute\FromFiles;
use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ShareLink\CreateShareLinkRequest;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Exception\BadRequestException;
use SmolCms\Service\Core\RequestMapper;
use SmolCms\TestUtils\SimpleTestCase;

class RequestMapperTest extends SimpleTestCase
{
    private RequestMapper $requestMapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requestMapper = new RequestMapper();
    }

    public function testMapRequest_returnsRawRequestWhenHandlerTakesRequest(): void
    {
        $request = $this->createRequest();
        $controller = new TestController();

        $result = $this->requestMapper->mapRequest($request, $controller, 'requestAction');

        self::assertSame($request, $result);
    }

    public function testMapRequest_mapsPostParamsIntoValidatedRequest(): void
    {
        $request = $this->createRequest(postParams: ['name' => 'Alice', 'email' => 'alice@example.com']);
        $controller = new TestController();

        $result = $this->requestMapper->mapRequest($request, $controller, 'validatedAction');

        self::assertInstanceOf(SimpleTestRequest::class, $result);
        self::assertSame('Alice', $result->name);
        self::assertSame('alice@example.com', $result->email);
    }

    public function testMapRequest_postParamsTakePriorityOverGetParams(): void
    {
        $request = $this->createRequest(
            postParams: ['name' => 'PostName'],
            getParams: ['name' => 'GetName'],
        );
        $controller = new TestController();

        $result = $this->requestMapper->mapRequest($request, $controller, 'validatedAction');

        self::assertInstanceOf(SimpleTestRequest::class, $result);
        self::assertSame('PostName', $result->name);
    }

    public function testMapRequest_missingParamsDefaultToNull(): void
    {
        $request = $this->createRequest(postParams: ['name' => 'Bob']);
        $controller = new TestController();

        $result = $this->requestMapper->mapRequest($request, $controller, 'validatedAction');

        self::assertInstanceOf(SimpleTestRequest::class, $result);
        self::assertSame('Bob', $result->name);
        self::assertNull($result->email);
    }

    public function testMapRequest_rawRequestIsInjectedIntoMappedObject(): void
    {
        $request = $this->createRequest();
        $controller = new TestController();

        $result = $this->requestMapper->mapRequest($request, $controller, 'validatedAction');

        self::assertInstanceOf(SimpleTestRequest::class, $result);
        self::assertSame($request, $result->rawRequest);
    }

    public function testMapRequest_mapsFilesIntoValidatedRequest(): void
    {
        $files = [
            'image' => [
                'name' => 'image.jpg',
                'tmp_name' => '/tmp/image.jpg',
            ],
        ];
        $request = $this->createRequest(files: $files);
        $controller = new TestController();

        $result = $this->requestMapper->mapRequest($request, $controller, 'filesAction');

        self::assertInstanceOf(FilesTestRequest::class, $result);
        self::assertSame($files, $result->files);
    }

    public function testMapRequest_mapsFromFilesRegardlessOfParameterName(): void
    {
        $files = ['image' => ['name' => 'image.jpg', 'tmp_name' => '/tmp/image.jpg']];
        $request = $this->createRequest(files: $files);

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'multipleFilesAction');

        self::assertInstanceOf(MultipleFilesTestRequest::class, $result);
        self::assertSame($files, $result->files);
        self::assertSame($files, $result->attachments);
    }

    public function testMapRequest_mapsNullFilesWhenRequestHasNoUploads(): void
    {
        $request = $this->createRequest();

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'filesAction');

        self::assertInstanceOf(FilesTestRequest::class, $result);
        self::assertNull($result->files);
    }

    public function testMapRequest_mapsTheWholePostBodyIntoAFromBodyParameter(): void
    {
        $body = [
            'rawId' => 'credential-id',
            'type' => 'public-key',
            'response' => ['signature' => 'signature'],
        ];
        $request = $this->createRequest(
            postParams: $body,
            getParams: ['payload' => ['from' => 'query']],
        );

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'bodyAction');

        self::assertInstanceOf(BodyTestRequest::class, $result);
        self::assertSame($body, $result->payload);
    }

    public function testMapRequest_mapsNullFromBodyWhenThereIsNoPostBody(): void
    {
        $request = $this->createRequest(getParams: ['payload' => ['from' => 'query']]);

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'bodyAction');

        self::assertInstanceOf(BodyTestRequest::class, $result);
        self::assertNull($result->payload);
    }

    public function testMapRequest_doesNotMapFilesToAnUnmarkedParameterNamedFiles(): void
    {
        $request = $this->createRequest(files: ['image' => ['name' => 'image.jpg']]);

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'unmarkedFilesAction');

        self::assertInstanceOf(UnmarkedFilesTestRequest::class, $result);
        self::assertNull($result->files);
    }

    public function testMapRequest_throwsBadRequestExceptionWhenFromFilesParameterHasTheWrongType(): void
    {
        $request = $this->createRequest(files: ['image' => ['name' => 'image.jpg']]);

        $this->expectException(BadRequestException::class);
        $this->requestMapper->mapRequest($request, new TestController(), 'wrongFilesTypeAction');
    }

    public function testMapRequest_mapsQueryOnlyParameterFromQueryString(): void
    {
        $request = $this->createRequest(
            postParams: ['id' => 'post-id'],
            getParams: ['id' => 'query-id'],
        );

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'queryAction');

        self::assertInstanceOf(QueryOnlyTestRequest::class, $result);
        self::assertSame('query-id', $result->id);
    }

    public function testMapRequest_explicitNullPostValueOverridesQueryAndDefault(): void
    {
        $request = $this->createRequest(
            postParams: ['labeledName' => null],
            getParams: ['labeledName' => 'from-query'],
        );

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'defaultsAction');

        self::assertInstanceOf(DefaultsTestRequest::class, $result);
        self::assertNull($result->labeledName);
    }

    public function testMapRequest_explicitNullQueryValueIsNotReplacedByDefault(): void
    {
        $request = $this->createRequest(
            postParams: ['queryValue' => 'from-body'],
            getParams: ['queryValue' => null],
        );

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'defaultsAction');

        self::assertInstanceOf(DefaultsTestRequest::class, $result);
        self::assertNull($result->queryValue);
    }

    public function testMapRequest_explicitNullFallbackQueryValueIsNotReplacedByDefault(): void
    {
        $request = $this->createRequest(getParams: ['labeledName' => null]);

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'defaultsAction');

        self::assertInstanceOf(DefaultsTestRequest::class, $result);
        self::assertNull($result->labeledName);
    }

    public function testMapRequest_absentOptionalParametersUseConstructorDefaults(): void
    {
        $request = $this->createRequest();

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'defaultsAction');

        self::assertInstanceOf(DefaultsTestRequest::class, $result);
        self::assertSame('default-name', $result->labeledName);
        self::assertSame('default-query', $result->queryValue);
    }

    public function testMapRequest_createShareLinkRequestUsesPermanentDefault(): void
    {
        $request = $this->createRequest(postParams: [
            'page' => 'expense_calculator',
            'parameters' => ['calculation' => '1'],
        ]);

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'createShareLinkAction');

        self::assertInstanceOf(CreateShareLinkRequest::class, $result);
        self::assertFalse($result->permanent);
        self::assertNull($result->name);
    }

    public function testMapRequest_throwsBadRequestExceptionOnWrongTypeForDefaultedBodyParameter(): void
    {
        $request = $this->createRequest(postParams: ['labeledName' => ['not-a-string']]);

        $this->expectException(BadRequestException::class);
        $this->requestMapper->mapRequest($request, new TestController(), 'defaultsAction');
    }

    public function testMapRequest_throwsBadRequestExceptionOnWrongTypeForQueryParameter(): void
    {
        $request = $this->createRequest(getParams: ['queryValue' => ['not-a-string']]);

        $this->expectException(BadRequestException::class);
        $this->requestMapper->mapRequest($request, new TestController(), 'defaultsAction');
    }

    public function testMapRequest_mapsEmptyRequestUsingInheritedConstructor(): void
    {
        $request = $this->createRequest();

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'emptyAction');

        self::assertInstanceOf(EmptyRequest::class, $result);
        self::assertSame($request, $result->rawRequest);
    }

    public function testMapRequestSkipsBuiltinPathParameters(): void
    {
        $request = $this->createRequest(postParams: ['name' => 'Alice']);

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'pathParamAction');

        self::assertInstanceOf(SimpleTestRequest::class, $result);
        self::assertSame('Alice', $result->name);
        self::assertSame($request, $result->rawRequest);
    }

    public function testMapRequestIgnoresFilesWhenRequestTypeDoesNotDeclareFiles(): void
    {
        $request = $this->createRequest(files: ['image' => ['name' => 'image.jpg']]);

        $result = $this->requestMapper->mapRequest($request, new TestController(), 'emptyAction');

        self::assertInstanceOf(EmptyRequest::class, $result);
        self::assertSame($request, $result->rawRequest);
    }

    public function testMapRequest_throwsBadRequestExceptionOnTypeError(): void
    {
        $request = $this->createRequest(postParams: []);
        $controller = new TestController();

        $this->expectException(BadRequestException::class);
        $this->requestMapper->mapRequest($request, $controller, 'strictAction');
    }

    public function testMapRequest_throwsBadRequestExceptionOnMalformedMappedValue(): void
    {
        $request = $this->createRequest(postParams: ['required' => ['not a string']]);
        $controller = new TestController();

        $this->expectException(BadRequestException::class);
        $this->requestMapper->mapRequest($request, $controller, 'strictAction');
    }

    public function testMapRequest_throwsRuntimeExceptionWhenNoRequestParameterFound(): void
    {
        $request = $this->createRequest();
        $controller = new TestController();

        $this->expectException(RuntimeException::class);
        $this->requestMapper->mapRequest($request, $controller, 'noRequestAction');
    }

    private function createRequest(
        ?array $postParams = null,
        ?array $getParams = null,
        ?array $files = null,
    ): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'example.com', path: '/test'),
            method: HttpMethod::POST,
            postParams: $postParams,
            getParams: $getParams,
            files: $files,
        );
    }
}

readonly class SimpleTestRequest extends ValidatedRequest
{
    public function __construct(
        Request        $rawRequest,
        public ?string $name = null,
        public ?string $email = null,
    )
    {
        parent::__construct($rawRequest);
    }
}

readonly class StrictTestRequest extends ValidatedRequest
{
    public function __construct(
        Request       $rawRequest,
        public string $required,
    )
    {
        parent::__construct($rawRequest);
    }
}

readonly class FilesTestRequest extends ValidatedRequest
{
    public function __construct(
        Request      $rawRequest,
        #[FromFiles]
        public ?array $files,
    )
    {
        parent::__construct($rawRequest);
    }
}

readonly class MultipleFilesTestRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromFiles]
        public ?array $files,
        #[FromFiles]
        public ?array $attachments,
    ) {
        parent::__construct($rawRequest);
    }
}

readonly class UnmarkedFilesTestRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        public ?array $files = null,
    ) {
        parent::__construct($rawRequest);
    }
}

readonly class WrongFilesTypeTestRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromFiles]
        public string $files,
    ) {
        parent::__construct($rawRequest);
    }
}

readonly class QueryOnlyTestRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        public ?string $id,
    ) {
        parent::__construct($rawRequest);
    }
}

readonly class BodyTestRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromBody]
        public ?array $payload,
    ) {
        parent::__construct($rawRequest);
    }
}

readonly class DefaultsTestRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        public ?string $labeledName = 'default-name',
        #[FromQuery]
        public ?string $queryValue = 'default-query',
    ) {
        parent::__construct($rawRequest);
    }
}

class PlainObject
{
}

class TestController
{
    public function requestAction(Request $request): void
    {
    }

    public function validatedAction(SimpleTestRequest $request): void
    {
    }

    public function pathParamAction(string $projectId, int $fieldId, SimpleTestRequest $request): void
    {
    }

    public function strictAction(StrictTestRequest $request): void
    {
    }

    public function filesAction(FilesTestRequest $request): void
    {
    }

    public function multipleFilesAction(MultipleFilesTestRequest $request): void
    {
    }

    public function unmarkedFilesAction(UnmarkedFilesTestRequest $request): void
    {
    }

    public function wrongFilesTypeAction(WrongFilesTypeTestRequest $request): void
    {
    }

    public function queryAction(QueryOnlyTestRequest $request): void
    {
    }

    public function bodyAction(BodyTestRequest $request): void
    {
    }

    public function defaultsAction(DefaultsTestRequest $request): void
    {
    }

    public function createShareLinkAction(CreateShareLinkRequest $request): void
    {
    }

    public function emptyAction(EmptyRequest $request): void
    {
    }

    public function noRequestAction(PlainObject $something): void
    {
    }
}

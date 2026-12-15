<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Data\Request\ImageListRequest;
use SmolCms\Data\Request\ImageTagRemoveRequest;
use SmolCms\Data\Request\ImageTagsRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\TagCategoryCreateRequest;
use SmolCms\Data\Request\TagCreateRequest;
use SmolCms\Data\Request\TagDeleteRequest;
use SmolCms\Data\Request\TagListRequest;
use SmolCms\Data\Request\TagSuggestionSearchRequest;
use SmolCms\Data\Request\UserManagementUpdateRequest;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Exception\BadRequestException;
use SmolCms\Service\Core\Action\ValidationPreControllerAction;
use SmolCms\Service\Core\RequestMapper;
use SmolCms\Service\Core\ServiceResolver;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;

/**
 * Maps and validates real request classes through the same two steps the
 * pre-controller chain runs, without a database: services are stubbed through
 * the resolver the Validator hands to the attributes.
 */
class RequestBoundaryValidationTest extends SimpleTestCase
{
    #[Stub(ServiceResolver::class)]
    private ServiceResolver|\PHPUnit\Framework\MockObject\Stub $serviceResolver;

    #[Stub(TagService::class)]
    private TagService|\PHPUnit\Framework\MockObject\Stub $tagService;

    private RequestMapper $requestMapper;
    private RequestBoundaryController $controller;

    /** Resolves services through the stubs above. */
    private ValidationPreControllerAction $validationAction;

    /** Fails on any service lookup, for rules that must not need one. */
    private ValidationPreControllerAction $validationActionWithoutServices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requestMapper = new RequestMapper();
        $this->validationAction = new ValidationPreControllerAction(new Validator($this->serviceResolver));
        $this->validationActionWithoutServices = new ValidationPreControllerAction(new Validator(new TestServiceResolver()));
        $this->controller = new RequestBoundaryController();
        $this->serviceResolver
            ->method('getService')
            ->willReturnCallback(function (string $identifier): object {
                self::assertSame(TagService::class, $identifier, 'only TagService is expected to be resolved');
                return $this->tagService;
            });
    }

    public function testImageTagRemoveRequestAcceptsOneHundredCharacterTag(): void
    {
        $tag = str_repeat('x', 100);
        $mapped = $this->mapAndValidate(
            $this->createRequest(['imageId' => 7, 'tag' => $tag]),
            'removeAction',
        );

        self::assertInstanceOf(ImageTagRemoveRequest::class, $mapped);
        self::assertSame($tag, $mapped->tag);
    }

    public function testImageTagRemoveRequestRejectsOneHundredAndOneCharacterTag(): void
    {
        $this->assertBadRequest('removeAction', ['imageId' => 7, 'tag' => str_repeat('x', 101)]);
    }

    public function testImageTagRemoveRequestRejectsNamesTheServiceWouldThrowFor(): void
    {
        $this->assertBadRequest('removeAction', ['imageId' => 7, 'tag' => '   ']);
        $this->assertBadRequest('removeAction', ['imageId' => 7, 'tag' => 'has,comma']);
    }

    public function testImageTagRequestsRejectMissingImageId(): void
    {
        $this->assertBadRequest('removeAction', ['tag' => 'valid-tag']);
        $this->assertBadRequest('addAction', ['tags' => 'valid-tag']);
    }

    public function testImageTagsRequestRejectsMalformedEntriesInTheList(): void
    {
        $this->assertBadRequest('addAction', ['imageId' => 7, 'tags' => 'valid, ' . str_repeat('x', 101)]);
        $this->assertBadRequest('addAction', ['imageId' => 7, 'tags' => 'valid, , ' . "\u{00A0}"]);
        $this->assertBadRequest('addAction', ['imageId' => 7, 'tags' => str_repeat('tag,', TagInputLimits::MAX_TAG_COUNT) . 'tag']);
    }

    public function testImageTagsRequestAcceptsEmptyEntriesBetweenValidTags(): void
    {
        $mapped = $this->mapAndValidate($this->createRequest(['imageId' => 7, 'tags' => ' first, , second ']), 'addAction');

        self::assertInstanceOf(ImageTagsRequest::class, $mapped);
    }

    public function testImageListRequestRejectsMalformedUtf8AndOversizedTagFilters(): void
    {
        foreach ([
            "\xFF",
            "\xC3\x28",
            ' , ',
            str_repeat('x', TagInputLimits::MAX_TAG_LIST_LENGTH + 1),
            (TagInputLimits::MAX_TAG_COUNT + 1)
                |> array_fill(0, ?, 'tag')
                |> implode(',', ?),
            'valid, ' . str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1),
        ] as $tags) {
            $this->assertBadRequest('imageListAction', [], ['tags' => $tags], withoutServices: true);
        }

        $maxTags = TagInputLimits::MAX_TAG_COUNT
            |> array_fill(0, ?, str_repeat('x', TagInputLimits::MAX_TAG_LENGTH))
            |> implode(',', ?);
        $mapped = $this->mapAndValidate(
            $this->createRequest([], ['tags' => $maxTags]),
            'imageListAction',
            withoutServices: true,
        );
        self::assertInstanceOf(ImageListRequest::class, $mapped);
        self::assertSame($maxTags, $mapped->tags);
        self::assertNull($this->mapAndValidate($this->createRequest([]), 'imageListAction', withoutServices: true)->tags);
    }

    public function testTagSearchRequestsRejectMalformedUtf8AndOverlongQueries(): void
    {
        foreach (['tagSuggestAction', 'tagListAction'] as $handler) {
            foreach (["\xFF", "\xC3\x28", str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)] as $q) {
                $this->assertBadRequest($handler, [], ['q' => $q], withoutServices: true);
            }

            $maxQuery = '  ' . str_repeat('x', TagInputLimits::MAX_TAG_LENGTH) . '  ';
            $mapped = $this->mapAndValidate(
                $this->createRequest([], ['q' => $maxQuery]),
                $handler,
                withoutServices: true,
            );
            self::assertTrue($mapped instanceof TagSuggestionSearchRequest || $mapped instanceof TagListRequest);
            self::assertSame($maxQuery, $mapped->q);
            self::assertNull($this->mapAndValidate($this->createRequest([]), $handler, withoutServices: true)->q);
        }
    }

    public function testUserManagementUpdateRequestAcceptsSixtyNineCharacterDisplayName(): void
    {
        $displayName = str_repeat('D', 69);
        $mapped = $this->mapAndValidate(
            $this->createRequest(['displayName' => $displayName, 'accessLevel' => 100], ['id' => '1']),
            'updateAction',
        );

        self::assertInstanceOf(UserManagementUpdateRequest::class, $mapped);
        self::assertSame($displayName, $mapped->displayName);
    }

    public function testUserManagementUpdateRequestRejectsSeventyCharacterDisplayName(): void
    {
        $this->assertBadRequest('updateAction', ['displayName' => str_repeat('D', 70), 'accessLevel' => 100], ['id' => '1']);
    }

    public function testUserManagementUpdateRequestRejectsAccessLevelsWithoutEnumCase(): void
    {
        $this->assertBadRequest('updateAction', ['displayName' => 'Amy', 'accessLevel' => 150], ['id' => '1']);
        $this->assertBadRequest('updateAction', ['displayName' => 'Amy', 'accessLevel' => '100'], ['id' => '1']);
    }

    public function testUserManagementUpdateRequestRejectsUnknownUserState(): void
    {
        $this->assertBadRequest('updateAction', ['displayName' => 'Amy', 'accessLevel' => 100, 'state' => 'deleted'], ['id' => '1']);
        $this->assertBadRequest('updateAction', ['displayName' => 'Amy', 'accessLevel' => 100, 'state' => ''], ['id' => '1']);
    }

    public function testUserManagementUpdateRequestAcceptsEveryEnumCase(): void
    {
        foreach ([100, 200, 300, 400, 500, 600] as $accessLevel) {
            $mapped = $this->mapAndValidate(
                $this->createRequest(['displayName' => 'Amy', 'accessLevel' => $accessLevel, 'state' => 'banned'], ['id' => '1']),
                'updateAction',
            );
            self::assertSame($accessLevel, $mapped->accessLevel);
            self::assertSame('banned', $mapped->state);
        }
    }

    public function testTagCreateRequestRejectsMalformedNamesBeforeAnyLookup(): void
    {
        $this->assertBadRequest('createTagAction', ['name' => ''], withoutServices: true);
        $this->assertBadRequest('createTagAction', ['name' => '   '], withoutServices: true);
        $this->assertBadRequest('createTagAction', ['name' => 'contains,comma'], withoutServices: true);
        $this->assertBadRequest(
            'createTagAction',
            ['name' => str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)],
            withoutServices: true,
        );
        $this->assertBadRequest('createTagAction', [], withoutServices: true);
    }

    public function testTagCreateRequestRejectsUnknownCategoryThroughTheResolvedService(): void
    {
        $this->tagService
            ->method('categoryExists')
            ->willReturnCallback(static fn(string $name): bool => strcasecmp(trim($name), 'Artist') === 0);

        $this->assertBadRequest('createTagAction', ['name' => 'tag', 'category' => 'Missing category']);

        $mapped = $this->mapAndValidate($this->createRequest(['name' => 'tag', 'category' => ' aRtIsT ']), 'createTagAction');
        self::assertInstanceOf(TagCreateRequest::class, $mapped);
    }

    public function testTagCreateRequestSkipsTheLookupWithoutACategory(): void
    {
        $mapped = $this->mapAndValidate(
            $this->createRequest(['name' => 'tag']),
            'createTagAction',
            withoutServices: true,
        );

        self::assertInstanceOf(TagCreateRequest::class, $mapped);
        self::assertNull($mapped->category);
    }

    public function testTagCategoryCreateAndDeleteRequestsShareTheTagNameRule(): void
    {
        $this->assertBadRequest('createCategoryAction', ['name' => 'has,comma'], withoutServices: true);
        $this->assertBadRequest('createCategoryAction', ['name' => ' '], withoutServices: true);
        $this->assertBadRequest('deleteTagAction', ['name' => '   '], withoutServices: true);
        $this->assertBadRequest('deleteTagAction', ['name' => 'tag,'], withoutServices: true);

        self::assertInstanceOf(
            TagCategoryCreateRequest::class,
            $this->mapAndValidate($this->createRequest(['name' => '  Artist  ']), 'createCategoryAction', withoutServices: true),
        );
        self::assertInstanceOf(
            TagDeleteRequest::class,
            $this->mapAndValidate($this->createRequest(['name' => '  TAGME  ']), 'deleteTagAction', withoutServices: true),
        );
    }

    /** Asserts that mapping and validating the parameters fails with a 400-mapped error. */
    private function assertBadRequest(string $handler, array $postParams, ?array $getParams = null, bool $withoutServices = false): void
    {
        try {
            $this->mapAndValidate($this->createRequest($postParams, $getParams), $handler, $withoutServices);
        } catch (BadRequestException $exception) {
            self::assertStringContainsString(RequestBoundaryController::class . "::$handler", $exception->getMessage());
            return;
        }
        self::fail("Expected a validation failure for $handler with " . json_encode($postParams, JSON_THROW_ON_ERROR));
    }

    private function mapAndValidate(Request $request, string $handler, bool $withoutServices = false): ValidatedRequest
    {
        $mappedRequest = $this->requestMapper->mapRequest($request, $this->controller, $handler);
        self::assertInstanceOf(ValidatedRequest::class, $mappedRequest);
        $handlerArguments = ['request' => $mappedRequest];
        $action = $withoutServices ? $this->validationActionWithoutServices : $this->validationAction;
        $action->process($request, $this->controller, $handler, $handlerArguments);
        return $mappedRequest;
    }

    /** @param array<string, mixed> $postParams */
    private function createRequest(array $postParams, ?array $getParams = null): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'example.test', path: '/api/test'),
            method: HttpMethod::POST,
            postParams: $postParams,
            getParams: $getParams,
        );
    }
}

final class RequestBoundaryController
{
    public function removeAction(ImageTagRemoveRequest $request): void
    {
    }

    public function addAction(ImageTagsRequest $request): void
    {
    }

    public function updateAction(UserManagementUpdateRequest $request): void
    {
    }

    public function createTagAction(TagCreateRequest $request): void
    {
    }

    public function createCategoryAction(TagCategoryCreateRequest $request): void
    {
    }

    public function deleteTagAction(TagDeleteRequest $request): void
    {
    }

    public function imageListAction(ImageListRequest $request): void
    {
    }

    public function tagSuggestAction(TagSuggestionSearchRequest $request): void
    {
    }

    public function tagListAction(TagListRequest $request): void
    {
    }
}

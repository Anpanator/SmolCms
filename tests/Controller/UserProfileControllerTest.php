<?php
declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class UserProfileControllerTest extends FunctionalTestCase
{
    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private SessionService $sessionService;

    private Url $settingsUrl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settingsUrl = new Url(protocol: 'https', host: 'localhost', path: '/settings');
    }

    public function testPostAction_SuccessfulUpdate(): void
    {
        $this->loginUser('update-test-user', 'Old Name');
        $userData = $this->sessionService->getUserData();
        $this->assertNotNull($userData);

        $request = new Request(
            url: $this->settingsUrl,
            method: HttpMethod::POST,
            postParams: ['displayName' => 'Updated Name']
        );
        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::OK, $response->getStatus());
        $this->assertSame(HttpContentType::JSON->value, $response->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        $this->assertSame(
            [
                'user' => [
                    'id' => $userData->id,
                    'displayName' => 'Updated Name',
                    'accessLevel' => $userData->accessLevel->value,
                ],
            ],
            json_decode((string)$response->getContent(), true)
        );

        $updatedUserData = $this->sessionService->getUserData();
        $this->assertNotNull($updatedUserData);
        $this->assertSame('Updated Name', $updatedUserData->displayName);

        $savedUser = $this->userService->findOneById($userData->id);
        $this->assertNotNull($savedUser);
        $this->assertSame('Updated Name', $savedUser->getDisplayName());
    }

    public function testPostAction_RequiresAuthentication(): void
    {
        $request = new Request(
            url: $this->settingsUrl,
            method: HttpMethod::POST,
            postParams: ['displayName' => 'Should Not Work']
        );
        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::UNAUTHORIZED, $response->getStatus());
        $this->assertNull($response->getContent());
        $this->assertNull($this->sessionService->getUserData());
    }

    public function testPostAction_UnauthenticatedMalformedRequestIsRejectedBeforeValidation(): void
    {
        $request = new Request(
            url: $this->settingsUrl,
            method: HttpMethod::POST,
            postParams: null
        );

        $response = $this->simulateRequest($request);

        $this->assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        $this->assertNull($response->getContent());
    }

    public function testPostAction_EmptyDisplayName(): void
    {
        $this->loginUser('empty-name-test-user', 'Empty Name Test');

        $request = new Request(
            url: $this->settingsUrl,
            method: HttpMethod::POST,
            postParams: ['displayName' => '']
        );
        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::BAD_REQUEST, $response->getStatus());
        $this->assertNull($response->getContent());
    }

    public function testPostAction_NullPostParams(): void
    {
        $this->loginUser('null-params-test-user', 'Null Params Test');

        $request = new Request(
            url: $this->settingsUrl,
            method: HttpMethod::POST,
            postParams: null
        );
        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::BAD_REQUEST, $response->getStatus());
        $this->assertNull($response->getContent());
    }

    public function testUpdateBlacklistedTagsRequiresAuthentication(): void
    {
        $response = $this->simulateBlacklistedTagsRequest(['blacklistedTags' => 'ai generated']);

        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testUpdateBlacklistedTagsNormalizesAllowsMetaTagsAndClears(): void
    {
        $this->loginUser('blacklist-settings-user', 'Blacklist Settings User');
        $userData = $this->sessionService->getUserData();
        self::assertNotNull($userData);

        $saved = $this->simulateBlacklistedTagsRequest([
            'blacklistedTags' => ' AI Generated, Rating: Hardcore, rating: hardcore, date: >2026-01-01 ',
        ]);
        self::assertSame(HttpStatus::OK, $saved->getStatus());
        self::assertSame(
            ['ai generated', 'rating: hardcore', 'date: >2026-01-01'],
            json_decode((string)$saved->getContent(), true, JSON_THROW_ON_ERROR)['blacklistedTags'],
        );
        self::assertSame(
            ['ai generated', 'rating: hardcore', 'date: >2026-01-01'],
            $this->userService->getBlacklistedTags($userData->id),
        );

        $six = $this->simulateBlacklistedTagsRequest([
            'blacklistedTags' => 'one, two, three, four, five, rating: hardcore',
        ]);
        self::assertSame(HttpStatus::OK, $six->getStatus());
        self::assertSame(
            ['one', 'two', 'three', 'four', 'five', 'rating: hardcore'],
            $this->userService->getBlacklistedTags($userData->id),
        );

        $cleared = $this->simulateBlacklistedTagsRequest(['blacklistedTags' => '']);
        self::assertSame(HttpStatus::OK, $cleared->getStatus());
        self::assertSame(['blacklistedTags' => []], json_decode((string)$cleared->getContent(), true, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->userService->getBlacklistedTags($userData->id));

        $whitespaceCleared = $this->simulateBlacklistedTagsRequest(['blacklistedTags' => ' , ']);
        self::assertSame(HttpStatus::OK, $whitespaceCleared->getStatus());
        self::assertSame([], $this->userService->getBlacklistedTags($userData->id));
    }

    public function testUpdateBlacklistedTagsRejectsMissingOverlongAndTooManyEntries(): void
    {
        $this->loginUser('blacklist-invalid-user', 'Blacklist Invalid User');
        $userData = $this->sessionService->getUserData();
        self::assertNotNull($userData);
        $this->userService->updateBlacklistedTags($userData->id, 'rating: hardcore');

        $invalidPayloads = [
            [],
            ['blacklistedTags' => null],
            ['blacklistedTags' => ['ai generated']],
            ['blacklistedTags' => 'one, two, three, four, five, six, seven'],
            ['blacklistedTags' => 'valid, ' . str_repeat('x', 101)],
            ['blacklistedTags' => "\xFF"],
        ];
        foreach ($invalidPayloads as $payload) {
            $response = $this->simulateBlacklistedTagsRequest($payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE));
            self::assertNull($response->getContent());
        }
        self::assertSame(['rating: hardcore'], $this->userService->getBlacklistedTags($userData->id));
    }

    /** @param array<string, mixed> $params */
    private function simulateBlacklistedTagsRequest(array $params): \SmolCms\Data\Response\Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/profile/blacklisted-tags'),
            method: HttpMethod::POST,
            postParams: $params,
        ));
    }
}

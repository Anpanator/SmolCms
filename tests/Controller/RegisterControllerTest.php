<?php
declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class RegisterControllerTest extends FunctionalTestCase
{
    #[Autowire]
    private UserService $userService;

    private Url $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->url = new Url(
            protocol: 'https',
            host: 'localhost',
            path: '/register'
        );
    }

    public function testPostAction_SuccessfulRegistration(): void
    {
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'email' => 'user@example.com',
                'password' => 'long-enough-password',
                'passwordRepeat' => 'long-enough-password',
                'displayName' => 'Test User',
                'loginName' => 'testuser',
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::CREATED, $response->getStatus());
        $this->assertSame(HttpContentType::JSON->value, $response->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        $this->assertSame(['created' => true], json_decode((string)$response->getContent(), true));

        $savedUser = $this->userService->findOneByLoginName('testuser');
        $this->assertNotNull($savedUser);
        $this->assertSame('Test User', $savedUser->getDisplayName());
        $this->assertSame('testuser', $savedUser->getLoginName());
    }

    public function testPostAction_PublicRegistrationSucceedsForLoggedInUser(): void
    {
        $this->loginUser('register-session-user-' . bin2hex(random_bytes(4)), 'Existing Session User');
        $loginName = 'registered-while-logged-in-' . bin2hex(random_bytes(4));
        $displayName = 'Registered While Logged In';
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'email' => 'user@example.com',
                'password' => 'long-enough-password',
                'passwordRepeat' => 'long-enough-password',
                'displayName' => $displayName,
                'loginName' => $loginName,
            ],
        );

        $response = $this->simulateRequest($request);

        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        self::assertSame(HttpContentType::JSON->value, $response->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        self::assertSame(
            ['created' => true],
            json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR),
        );
        $savedUser = $this->userService->findOneByLoginName($loginName);
        self::assertNotNull($savedUser);
        self::assertSame($displayName, $savedUser->getDisplayName());
    }

    public function testPostAction_PasswordMismatch(): void
    {
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'email' => 'user@example.com',
                'password' => 'long-enough-password',
                'passwordRepeat' => 'different-password',
                'displayName' => 'Test User',
                'loginName' => 'testuser',
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::BAD_REQUEST, $response->getStatus());
        $this->assertNull($response->getContent());
    }

    public function testPostAction_DuplicateLoginName(): void
    {
        $existingUser = new UserEntity(
            id: null,
            loginName: 'duplicate-user',
            password: 'some-hashed-password',
            displayName: 'Existing User',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($existingUser);

        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'email' => 'other@example.com',
                'password' => 'long-enough-password',
                'passwordRepeat' => 'long-enough-password',
                'displayName' => 'Test User',
                'loginName' => 'duplicate-user',
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::CONFLICT, $response->getStatus());
    }

    public function testPostAction_NullPostParams(): void
    {
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: null
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::BAD_REQUEST, $response->getStatus());
    }

    public function testPostAction_ShortPassword(): void
    {
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'email' => 'user@example.com',
                'password' => 'short',
                'passwordRepeat' => 'short',
                'displayName' => 'Test User',
                'loginName' => 'testuser',
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::BAD_REQUEST, $response->getStatus());
    }

    public function testPostAction_InvalidEmail(): void
    {
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'email' => 'not-an-email',
                'password' => 'long-enough-password',
                'passwordRepeat' => 'long-enough-password',
                'displayName' => 'Test User',
                'loginName' => 'testuser',
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::BAD_REQUEST, $response->getStatus());
    }

    public function testPostAction_RejectsPasswordRepeatOverByteLimit(): void
    {
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'email' => 'user@example.com',
                'password' => str_repeat('a', 72),
                'passwordRepeat' => str_repeat('ä', 40),
                'displayName' => 'Test User',
                'loginName' => 'byte-limit-repeat-' . bin2hex(random_bytes(4)),
            ],
        );

        $response = $this->simulateRequest($request);

        self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
    }

    public function testPostAction_Rejects72CharacterMultibytePasswordOverByteLimit(): void
    {
        $multibytePassword = str_repeat('ä', 72);
        self::assertSame(144, strlen($multibytePassword));

        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'email' => 'user@example.com',
                'password' => $multibytePassword,
                'passwordRepeat' => $multibytePassword,
                'displayName' => 'Test User',
                'loginName' => 'multibyte-limit-' . bin2hex(random_bytes(4)),
            ],
        );

        $response = $this->simulateRequest($request);

        self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
    }

    public function testPostAction_AcceptsMultibytePasswordAtByteLimit(): void
    {
        $multibytePassword = str_repeat('ä', 36);
        self::assertSame(72, strlen($multibytePassword));

        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'email' => 'user@example.com',
                'password' => $multibytePassword,
                'passwordRepeat' => $multibytePassword,
                'displayName' => 'Test User',
                'loginName' => 'multibyte-at-limit-' . bin2hex(random_bytes(4)),
            ],
        );

        $response = $this->simulateRequest($request);

        self::assertSame(HttpStatus::CREATED, $response->getStatus());
    }
}

<?php
declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\RouteEnum;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\UserFixtureTrait;

class UserThemeControllerTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private ApiKeyService $apiKeyService;

    public function testPatchChangesOnlyTheCurrentActorAndSessionDeliversTheSavedTheme(): void
    {
        $this->loginUser('theme-endpoint-user', 'Theme Endpoint User');
        $userId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($userId);
        $other = $this->createUserFixture('theme-other-user', 'Other Theme User');

        $response = $this->simulateRequest($this->themeRequest(['theme' => 'dark']));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(['theme' => 'dark'], $this->body($response));
        $saved = $this->userService->findOneById($userId);
        self::assertNotNull($saved);
        self::assertSame('dark', $saved->getTheme());
        self::assertSame(AccessLevel::NOVICE, $saved->getAccessLevel());
        self::assertSame('active', $saved->getState());
        self::assertSame('light', $this->userService->findOneById($other->getId())?->getTheme());

        $session = $this->simulateRequest(new Request(
            url: $this->url(RouteEnum::API_SESSION->path()),
            method: HttpMethod::GET,
        ));
        $sessionBody = $this->body($session);
        self::assertSame(HttpStatus::OK, $session->getStatus());
        self::assertSame('dark', $sessionBody['theme']);
        self::assertSame($userId, $sessionBody['user']['id']);

        $light = $this->simulateRequest($this->themeRequest(['theme' => 'light']));
        self::assertSame(HttpStatus::OK, $light->getStatus());
        self::assertSame(['theme' => 'light'], $this->body($light));
        self::assertSame('light', $this->userService->findOneById($userId)?->getTheme());
    }

    public function testPatchRejectsMissingInvalidAndWronglyTypedThemes(): void
    {
        $this->loginUser('theme-validation-user', 'Theme Validation User');

        foreach ([
            null,
            [],
            ['theme' => null],
            ['theme' => ''],
            ['theme' => 'sepia'],
            ['theme' => 'DARK'],
            ['theme' => 1],
            ['theme' => true],
            ['theme' => ['dark']],
        ] as $params) {
            $response = $this->simulateRequest($this->themeRequest($params));
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
            self::assertNull($response->getContent());
        }

        self::assertSame(
            'light',
            $this->userService->findOneById($this->sessionService->getUserData()?->id)?->getTheme(),
        );
    }

    public function testPatchRequiresCookieAuthenticationAndCsrfButNotAnApiKey(): void
    {
        $anonymous = $this->simulateRequest($this->themeRequest(['theme' => 'dark']));
        self::assertSame(HttpStatus::UNAUTHORIZED, $anonymous->getStatus());

        $this->loginUser('theme-csrf-user', 'Theme CSRF User');
        $userId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($userId);

        $withoutSignals = $this->simulateRequest($this->themeRequest(['theme' => 'dark']), false);
        self::assertSame(HttpStatus::FORBIDDEN, $withoutSignals->getStatus());
        self::assertSame('light', $this->userService->findOneById($userId)?->getTheme());

        $token = $this->sessionService->getCsrfToken();
        self::assertIsString($token);
        $withToken = $this->simulateRequest($this->themeRequest(
            ['theme' => 'dark'],
            [HttpHeader::X_CSRF_TOKEN->value => $token],
        ), false);
        self::assertSame(HttpStatus::OK, $withToken->getStatus());

        $apiKey = $this->apiKeyService->generateForUser($userId);
        $this->sessionService->destroySession();
        $apiKeyResponse = $this->simulateRequest($this->themeRequest(
            ['theme' => 'light'],
            [
                HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey,
                HttpHeader::SEC_FETCH_SITE->value => 'same-origin',
            ],
        ));
        self::assertSame(HttpStatus::UNAUTHORIZED, $apiKeyResponse->getStatus());
        self::assertSame('dark', $this->userService->findOneById($userId)?->getTheme());
    }

    public function testPreferenceSurvivesLogoutAndIsReturnedByFreshLogin(): void
    {
        $loginName = 'theme-persistence-user';
        $this->loginUser($loginName, 'Theme Persistence User');
        $userId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($userId);
        self::assertSame(HttpStatus::OK, $this->simulateRequest(
            $this->themeRequest(['theme' => 'dark']),
        )->getStatus());

        $logout = $this->simulateRequest(new Request(
            url: $this->url(RouteEnum::LOGOUT->path()),
            method: HttpMethod::POST,
        ));
        self::assertSame(HttpStatus::NO_CONTENT, $logout->getStatus());
        $anonymous = $this->simulateRequest(new Request(
            url: $this->url(RouteEnum::API_SESSION->path()),
            method: HttpMethod::GET,
        ));
        self::assertSame('light', $this->body($anonymous)['theme']);
        self::assertNull($this->body($anonymous)['user']);

        $login = $this->simulateRequest(new Request(
            url: $this->url(RouteEnum::LOGIN_POST->path()),
            method: HttpMethod::POST,
            postParams: ['loginName' => $loginName, 'password' => 'secure-password-123'],
        ));
        self::assertSame(HttpStatus::OK, $login->getStatus());
        self::assertSame('dark', $this->body($login)['theme']);
        self::assertSame('dark', $this->userService->findOneById($userId)?->getTheme());
    }

    /** @param array<string, mixed>|null $params @param array<string, string> $headers */
    private function themeRequest(?array $params, array $headers = []): Request
    {
        return new Request(
            url: $this->url(RouteEnum::API_PROFILE_THEME->path()),
            method: HttpMethod::PATCH,
            headers: $headers,
            postParams: $params,
            contentType: 'application/json',
            bodyPresent: $params !== null,
        );
    }

    private function url(string $path): Url
    {
        return new Url(protocol: 'https', host: 'localhost', path: $path);
    }

    /** @return array<string, mixed> */
    private function body($response): array
    {
        $decoded = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }
}

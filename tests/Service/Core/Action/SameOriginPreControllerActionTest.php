<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Action;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Action\SameOriginPreControllerAction;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Attribute\CorsEnabled;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

class SameOriginPreControllerActionTest extends SimpleTestCase
{
    private const string CSRF_TOKEN = 'a-valid-session-csrf-token';

    private SameOriginPreControllerAction $action;

    #[Stub(SessionService::class)]
    private SessionService|\PHPUnit\Framework\MockObject\Stub $sessionService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->action = new SameOriginPreControllerAction(
            new CorsService(new HandlerMetadata(), allowedOrigins: ['https://localhost']),
            $this->sessionService,
        );
    }

    public function testAppliesOnlyToStateChangingMethods(): void
    {
        foreach ([HttpMethod::POST, HttpMethod::PUT, HttpMethod::PATCH, HttpMethod::DELETE] as $method) {
            $request = new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
                method: $method,
            );
            self::assertTrue($this->action->appliesTo(
                $request,
                new SameOriginPreControllerActionTest_PlainController(),
                'handler',
            ));
        }

        foreach ([HttpMethod::GET, HttpMethod::HEAD, HttpMethod::OPTIONS] as $method) {
            $request = new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
                method: $method,
            );
            self::assertFalse($this->action->appliesTo(
                $request,
                new SameOriginPreControllerActionTest_PlainController(),
                'handler',
            ));
        }
    }

    public function testProcessRejectsFetchMetadataFromOtherOrigins(): void
    {
        $response = $this->processRequest([
            HttpHeader::SEC_FETCH_SITE->value => 'same-site',
            HttpHeader::ORIGIN->value => 'https://localhost',
        ]);

        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessRejectsMismatchingOriginWhenFetchMetadataIsAbsent(): void
    {
        $response = $this->processRequest([HttpHeader::ORIGIN->value => 'https://evil.example']);

        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessRejectsDifferentSchemeOrPort(): void
    {
        foreach ([
            'http://localhost',
            'https://localhost:8443',
        ] as $origin) {
            $response = $this->processRequest([HttpHeader::ORIGIN->value => $origin]);
            self::assertNotNull($response, "$origin must not match the request origin");
            self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
        }
    }

    public function testProcessRejectsCrossOriginRefererWhenOriginIsAbsent(): void
    {
        $response = $this->processRequest([HttpHeader::REFERER->value => 'https://evil.example/form']);

        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessAllowsSameOriginButRejectsAnonymousRequestsWithoutBrowserSignals(): void
    {
        self::assertNull($this->processRequest([
            HttpHeader::SEC_FETCH_SITE->value => 'same-origin',
            HttpHeader::ORIGIN->value => 'https://LOCALHOST',
        ]));
        $response = $this->processRequest([]);
        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessAllowsAnonymousLoginWithPreSessionTokenWhenMetadataIsMissing(): void
    {
        $this->sessionService->method('validateCsrfToken')
            ->willReturnCallback(static fn(?string $token): bool => $token === self::CSRF_TOKEN);

        self::assertNull($this->processRequest([
            HttpHeader::X_CSRF_TOKEN->value => self::CSRF_TOKEN,
        ], path: '/login'));
    }

    public function testProcessRejectsKnownCrossOriginEvenWithAValidToken(): void
    {
        $this->sessionService->method('validateCsrfToken')->willReturn(true);

        foreach ([
            [HttpHeader::ORIGIN->value => 'https://evil.example'],
            [HttpHeader::REFERER->value => 'https://evil.example/form'],
        ] as $metadata) {
            $response = $this->processRequest([
                ...$metadata,
                HttpHeader::X_CSRF_TOKEN->value => self::CSRF_TOKEN,
            ], path: '/login');
            self::assertNotNull($response);
            self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
        }
    }

    public function testProcessAppliesCsrfToEveryUnsafeMethod(): void
    {
        $this->expectAuthenticatedSession();

        foreach ([HttpMethod::POST, HttpMethod::PUT, HttpMethod::PATCH, HttpMethod::DELETE] as $method) {
            $response = $this->processRequest([], method: $method);
            self::assertNotNull($response, $method->value . ' must require CSRF protection');
            self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
        }
    }

    public function testProcessRejectsSessionRequestWithoutFetchMetadataOrToken(): void
    {
        $this->expectAuthenticatedSession();

        $response = $this->processRequest([]);

        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessRejectsSessionRequestWithOnlyARefererAndNoToken(): void
    {
        $this->expectAuthenticatedSession();

        $response = $this->processRequest([HttpHeader::REFERER->value => 'https://localhost/page']);

        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessAllowsSessionRequestWithAValidTokenWhenFetchMetadataIsAbsent(): void
    {
        $this->expectAuthenticatedSession();

        self::assertNull($this->processRequest([
            HttpHeader::X_CSRF_TOKEN->value => self::CSRF_TOKEN,
        ]));
    }

    public function testProcessRejectsAnInvalidTokenEvenWithSameOriginFetchMetadata(): void
    {
        $this->expectAuthenticatedSession();

        $response = $this->processRequest([
            HttpHeader::SEC_FETCH_SITE->value => 'same-origin',
            HttpHeader::X_CSRF_TOKEN->value => 'not-the-session-token',
        ], path: '/settings');

        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessAllowsAStaleTokenForLogoutWhenTheOriginIsVerified(): void
    {
        $this->expectAuthenticatedSession();

        foreach ([
            [HttpHeader::SEC_FETCH_SITE->value => 'same-origin'],
            [HttpHeader::ORIGIN->value => 'https://localhost'],
        ] as $metadata) {
            $response = $this->processRequest([
                ...$metadata,
                HttpHeader::X_CSRF_TOKEN->value => 'stale-session-token',
            ]);

            self::assertNull($response, 'logout must remain possible with a stale token');
        }
    }

    public function testProcessAllowsAStaleTokenForLoginWhenTheOriginIsVerified(): void
    {
        $this->expectAuthenticatedSession();

        $response = $this->processRequest([
            HttpHeader::SEC_FETCH_SITE->value => 'same-origin',
            HttpHeader::X_CSRF_TOKEN->value => 'stale-session-token',
        ], path: '/login');

        self::assertNull($response);
    }

    public function testProcessRejectsAStaleLogoutTokenWithoutFetchMetadata(): void
    {
        $this->expectAuthenticatedSession();

        $response = $this->processRequest([
            HttpHeader::X_CSRF_TOKEN->value => 'stale-session-token',
        ]);

        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessDoesNotDependOnTheRequestPortForBrowserMetadata(): void
    {
        $this->expectAuthenticatedSession();

        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', port: 8080, path: '/logout'),
            method: HttpMethod::POST,
            headers: [
                HttpHeader::SEC_FETCH_SITE->value => 'same-origin',
                HttpHeader::X_CSRF_TOKEN->value => 'stale-session-token',
            ],
        );
        $handlerArguments = [];

        self::assertNull(
            $this->action->process(
                $request,
                new SameOriginPreControllerActionTest_PlainController(),
                'logoutAction',
                $handlerArguments,
            ),
            'changing the exposed port must not invalidate browser same-origin metadata',
        );
    }

    public function testProcessAllowsAValidTokenWithSameOriginFetchMetadata(): void
    {
        $this->expectAuthenticatedSession();

        self::assertNull($this->processRequest([
            HttpHeader::SEC_FETCH_SITE->value => 'same-origin',
            HttpHeader::X_CSRF_TOKEN->value => self::CSRF_TOKEN,
        ]));
    }

    public function testProcessDoesNotApplyToSafeMethods(): void
    {
        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::GET,
            headers: [HttpHeader::SEC_FETCH_SITE->value => 'cross-site'],
        );
        $handlerArguments = [];

        self::assertNull($this->action->process(
            $request,
            new SameOriginPreControllerActionTest_PlainController(),
            'handler',
            $handlerArguments,
        ));
    }

    public function testProcessAllowsApiKeyRequestWithoutBrowserSignals(): void
    {
        self::assertNull($this->processRequest(
            [HttpHeader::AUTHORIZATION->value => 'Bearer ' . str_repeat('a', 64)],
            new SameOriginPreControllerActionTest_CorsController(),
            'upload',
        ));
    }

    public function testProcessAllowsNonCorsApiKeyRequestWithoutBrowserSignals(): void
    {
        $bearer = 'Bearer ' . str_repeat('b', 64);
        self::assertNull($this->processRequest(
            [HttpHeader::AUTHORIZATION->value => $bearer],
            new SameOriginPreControllerActionTest_ApiOnlyController(),
            'upload',
        ));

        $response = $this->processRequest(
            [
                HttpHeader::AUTHORIZATION->value => $bearer,
                HttpHeader::ORIGIN->value => 'https://evil.example',
                HttpHeader::SEC_FETCH_SITE->value => 'cross-site',
            ],
            new SameOriginPreControllerActionTest_ApiOnlyController(),
            'upload',
        );
        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessRejectsNonCorsApiKeyRequestWithSessionCookie(): void
    {
        $bearer = 'Bearer ' . str_repeat('c', 64);

        foreach ([
            [],
            [
                HttpHeader::ORIGIN->value => 'https://evil.example',
                HttpHeader::SEC_FETCH_SITE->value => 'cross-site',
            ],
        ] as $browserMetadata) {
            $response = $this->processRequest(
                [
                    HttpHeader::AUTHORIZATION->value => $bearer,
                    HttpHeader::COOKIE->value => 'session=abc123',
                    ...$browserMetadata,
                ],
                new SameOriginPreControllerActionTest_ApiOnlyController(),
                'upload',
            );

            self::assertNotNull($response);
            self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
        }
    }

    public function testProcessAllowsCrossOriginApiKeyRequestForCorsEnabledHandler(): void
    {
        self::assertNull($this->processRequest(
            $this->crossOriginApiKeyHeaders(),
            new SameOriginPreControllerActionTest_CorsController(),
            'upload',
        ));
    }

    public function testProcessRejectsCrossOriginRequestWithoutApiKey(): void
    {
        $response = $this->processRequest(
            [
                HttpHeader::ORIGIN->value => 'https://evil.example',
                HttpHeader::SEC_FETCH_SITE->value => 'cross-site',
            ],
            new SameOriginPreControllerActionTest_CorsController(),
            'upload',
        );

        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessRejectsCrossOriginApiKeyRequestWithSessionCookie(): void
    {
        $headers = $this->crossOriginApiKeyHeaders();
        $headers[HttpHeader::COOKIE->value] = 'session=abc123';

        $response = $this->processRequest(
            $headers,
            new SameOriginPreControllerActionTest_CorsController(),
            'upload',
        );

        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessRejectsCrossOriginApiKeyRequestForHandlerWithoutCors(): void
    {
        $response = $this->processRequest(
            $this->crossOriginApiKeyHeaders(),
            new SameOriginPreControllerActionTest_ApiOnlyController(),
            'upload',
        );

        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    public function testProcessRejectsBearerRequestForHandlerThatDoesNotAcceptApiKeys(): void
    {
        $this->expectAuthenticatedSession();

        $response = $this->processRequest(
            [HttpHeader::AUTHORIZATION->value => 'Bearer ' . str_repeat('a', 64)],
            new SameOriginPreControllerActionTest_PlainController(),
        );

        self::assertNotNull($response);
        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
    }

    private function expectAuthenticatedSession(): void
    {
        $this->sessionService->method('getUserData')
            ->willReturn(new SessionUserData(1, 'Session User', AccessLevel::NOVICE));
        $this->sessionService->method('getCsrfToken')
            ->willReturn(self::CSRF_TOKEN);
        $this->sessionService->method('validateCsrfToken')
            ->willReturnCallback(static fn(?string $token): bool => $token === self::CSRF_TOKEN);
    }

    /** @return array<string, string> */
    private function crossOriginApiKeyHeaders(): array
    {
        return [
            HttpHeader::AUTHORIZATION->value => 'Bearer ' . str_repeat('a', 64),
            HttpHeader::ORIGIN->value => 'https://evil.example',
            HttpHeader::SEC_FETCH_SITE->value => 'cross-site',
        ];
    }

    private function processRequest(
        array $headers,
        ?object $controller = null,
        string $handler = 'handler',
        HttpMethod $method = HttpMethod::POST,
        string $path = '/logout',
    ): ?Response
    {
        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: $method,
            headers: $headers,
        );
        $handlerArguments = [];
        return $this->action->process(
            $request,
            $controller ?? new SameOriginPreControllerActionTest_PlainController(),
            $handler,
            $handlerArguments,
        );
    }
}

class SameOriginPreControllerActionTest_PlainController
{
    public function handler(): void
    {
    }

    public function logoutAction(): void
    {
    }
}

class SameOriginPreControllerActionTest_CorsController
{
    #[CorsEnabled]
    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function upload(): void
    {
    }
}

class SameOriginPreControllerActionTest_ApiOnlyController
{
    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function upload(): void
    {
    }
}

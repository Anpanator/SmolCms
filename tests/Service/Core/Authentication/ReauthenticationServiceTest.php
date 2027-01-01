<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Authentication;

use DateTime;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Authentication\ReauthenticationService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\TestServices\ControllableClock;
use SmolCms\TestUtils\UserFixtureTrait;

class ReauthenticationServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private ReauthenticationService $reauthenticationService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private RequestIdentityService $requestIdentityService;

    #[Autowire]
    private Clock $clock;

    private ControllableClock $controllableClock;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::registerTestServices(
            new Service(
                identifier: Clock::class,
                class: ControllableClock::class,
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertInstanceOf(ControllableClock::class, $this->clock);
        $this->controllableClock = $this->clock;
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:00'));
        $this->requestIdentityService->clear();
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
        $_COOKIE = [];
        $_SESSION = [];
        parent::tearDown();
    }

    public function testRequireFreshConfirmationReturnsEmpty428AndConsumeIsSingleUse(): void
    {
        $user = $this->createUser('gate-single-use');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);

        self::assertSame(HttpStatus::OK, $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ))->getStatus());

        $missing = $this->reauthenticationService->requireFreshConfirmation();
        self::assertNotNull($missing);
        self::assertSame(HttpStatus::PRECONDITION_REQUIRED, $missing->getStatus());
        self::assertNull($missing->getContent());
        self::assertFalse($this->reauthenticationService->consumeConfirmation());

        $this->confirmWithPassword();
        self::assertNull($this->reauthenticationService->requireFreshConfirmation());
        self::assertTrue($this->reauthenticationService->consumeConfirmation());
        self::assertFalse($this->reauthenticationService->consumeConfirmation());

        $consumed = $this->reauthenticationService->requireFreshConfirmation();
        self::assertNotNull($consumed);
        self::assertSame(HttpStatus::PRECONDITION_REQUIRED, $consumed->getStatus());
        self::assertNull($consumed->getContent());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
    }

    public function testRequireFreshConfirmationWithoutActorReturns428(): void
    {
        $response = $this->reauthenticationService->requireFreshConfirmation();

        self::assertNotNull($response);
        self::assertSame(HttpStatus::PRECONDITION_REQUIRED, $response->getStatus());
        self::assertNull($response->getContent());
        self::assertFalse($this->reauthenticationService->consumeConfirmation());
    }

    public function testConfirmationExpiresAfterFiveMinutesAndIsCleared(): void
    {
        $user = $this->createUser('gate-expiry');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $this->confirmWithPassword();
        self::assertNull($this->reauthenticationService->requireFreshConfirmation());

        $this->controllableClock->setNow(new DateTime('2026-12-30 10:05:00'));

        $expired = $this->reauthenticationService->requireFreshConfirmation();
        self::assertNotNull($expired);
        self::assertSame(HttpStatus::PRECONDITION_REQUIRED, $expired->getStatus());
        self::assertNull($expired->getContent());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        self::assertFalse($this->reauthenticationService->consumeConfirmation());
    }

    public function testConfirmationClearsOnLogoutAndCannotBeConsumedAfterward(): void
    {
        $user = $this->createUser('gate-logout');
        $this->signIn($user);
        $this->confirmWithPassword();
        self::assertNull($this->reauthenticationService->requireFreshConfirmation());

        $logout = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
        ));
        self::assertSame(HttpStatus::NO_CONTENT, $logout->getStatus());

        $missing = $this->reauthenticationService->requireFreshConfirmation();
        self::assertNotNull($missing);
        self::assertSame(HttpStatus::PRECONDITION_REQUIRED, $missing->getStatus());
        self::assertNull($missing->getContent());
        self::assertFalse($this->reauthenticationService->consumeConfirmation());
    }

    public function testConfirmationClearsOnUserChangeAndIsNotReusableAcrossUsers(): void
    {
        $firstUser = $this->createUser('gate-user-one');
        $secondUser = $this->createUser('gate-user-two');
        $this->signIn($firstUser);
        $this->confirmWithPassword();
        self::assertNull($this->reauthenticationService->requireFreshConfirmation());

        $this->signIn($secondUser);
        $session = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ));
        self::assertSame(HttpStatus::OK, $session->getStatus());

        $missing = $this->reauthenticationService->requireFreshConfirmation();
        self::assertNotNull($missing);
        self::assertSame(HttpStatus::PRECONDITION_REQUIRED, $missing->getStatus());
        self::assertNull($missing->getContent());
        self::assertFalse($this->reauthenticationService->consumeConfirmation());

        $secondUserId = IdTestUtils::requireId($secondUser->getId());
        $this->confirmWithPassword();
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($secondUserId));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation(
            IdTestUtils::requireId($firstUser->getId()),
        ));
    }

    public function testRequireFreshConfirmationRejectsMalformedStoredConfirmation(): void
    {
        $user = $this->createUser('gate-malformed');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $this->sessionService->setWebAuthnReauthConfirmation($userId);

        foreach ([
            'not-an-array',
            [],
            ['userId' => (string)$userId, 'expiresAt' => time() + 300, 'logoutGeneration' => 0],
            ['userId' => $userId, 'expiresAt' => (string)(time() + 300), 'logoutGeneration' => 0],
            ['userId' => $userId, 'expiresAt' => time() + 300, 'logoutGeneration' => '0'],
        ] as $invalidConfirmation) {
            $_SESSION['webauthn']['reauthConfirmation'] = $invalidConfirmation;
            $response = $this->reauthenticationService->requireFreshConfirmation();
            self::assertNotNull($response);
            self::assertSame(HttpStatus::PRECONDITION_REQUIRED, $response->getStatus());
            self::assertNull($response->getContent());
            self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
            self::assertFalse($this->reauthenticationService->consumeConfirmation());
        }
    }

    public function testApiKeyIdentityCannotUseSessionConfirmation(): void
    {
        $user = $this->createUser('gate-api');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $this->confirmWithPassword();
        self::assertNull($this->reauthenticationService->requireFreshConfirmation());

        $this->requestIdentityService->setApiUser(
            new SessionUserData($userId, $user->getDisplayName(), $user->getAccessLevel()),
            $user,
        );

        $response = $this->reauthenticationService->requireFreshConfirmation();
        self::assertNotNull($response);
        self::assertSame(HttpStatus::PRECONDITION_REQUIRED, $response->getStatus());
        self::assertNull($response->getContent());
        self::assertFalse($this->reauthenticationService->consumeConfirmation());
    }

    private function createUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'reauth-service-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Reauth Service ' . $suffix,
            password: $this->hashTestPassword('secure-password-123'),
        );
    }

    private function signIn(UserEntity $user): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $this->sessionService->startSession();
        }
        $this->sessionService->setAuthenticatedUserData(new SessionUserData(
            IdTestUtils::requireId($user->getId()),
            $user->getDisplayName(),
            $user->getAccessLevel(),
        ));
    }

    private function confirmWithPassword(): void
    {
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/reauth'),
            method: HttpMethod::POST,
            postParams: ['password' => 'secure-password-123'],
        ));
        self::assertSame(HttpStatus::NO_CONTENT, $response->getStatus());
    }
}

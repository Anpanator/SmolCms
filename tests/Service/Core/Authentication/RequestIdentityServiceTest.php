<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Authentication;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\ContextService;
use SmolCms\TestUtils\SimpleTestCase;

class RequestIdentityServiceTest extends SimpleTestCase
{
    private ContextService $contextService;
    private RequestIdentityService $requestIdentityService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->contextService = new ContextService();
        $this->requestIdentityService = new RequestIdentityService($this->contextService);
    }

    public function testStartsWithoutAnIdentity(): void
    {
        self::assertNull($this->requestIdentityService->getUserData());
        self::assertNull($this->requestIdentityService->getUserId());
        self::assertNull($this->requestIdentityService->getAccessLevel());
        self::assertFalse($this->requestIdentityService->isAuthenticatedViaApi());
    }

    public function testSetSessionUserExposesTheRequestIdentityWithoutTheApiFlag(): void
    {
        $userData = new SessionUserData(7, 'Session User', AccessLevel::FELLOW);

        $this->requestIdentityService->setSessionUser($userData);

        self::assertSame($userData, $this->requestIdentityService->getUserData());
        self::assertSame(7, $this->requestIdentityService->getUserId());
        self::assertSame('Session User', $this->requestIdentityService->getUserData()?->displayName);
        self::assertSame(AccessLevel::FELLOW, $this->requestIdentityService->getAccessLevel());
        self::assertFalse($this->requestIdentityService->isAuthenticatedViaApi());
        self::assertSame($userData, $this->contextService->getContext(ContextKey::REQUEST_USER));
        self::assertFalse($this->contextService->getContext(ContextKey::AUTHENTICATED_VIA_API));
    }

    public function testSetApiUserExposesTheRequestIdentityAndTheApiFlag(): void
    {
        $userData = new SessionUserData(8, 'API User', AccessLevel::WIZARD);

        $this->requestIdentityService->setApiUser($userData);

        self::assertSame($userData, $this->requestIdentityService->getUserData());
        self::assertSame(8, $this->requestIdentityService->getUserId());
        self::assertSame(AccessLevel::WIZARD, $this->requestIdentityService->getAccessLevel());
        self::assertTrue($this->requestIdentityService->isAuthenticatedViaApi());
        self::assertTrue($this->contextService->getContext(ContextKey::AUTHENTICATED_VIA_API));
    }

    public function testClearDiscardsTheIdentityAndTheApiFlag(): void
    {
        $this->requestIdentityService->setApiUser(new SessionUserData(9, 'API User', AccessLevel::ADMIN));

        $this->requestIdentityService->clear();

        self::assertNull($this->requestIdentityService->getUserData());
        self::assertNull($this->contextService->getContext(ContextKey::REQUEST_USER));
        self::assertFalse($this->requestIdentityService->isAuthenticatedViaApi());
    }

    public function testReplacingAnApiIdentityWithASessionIdentityResetsTheApiFlag(): void
    {
        $this->requestIdentityService->setApiUser(new SessionUserData(1, 'API User', AccessLevel::ADMIN));

        $sessionUser = new SessionUserData(2, 'Session User', AccessLevel::NOVICE);
        $this->requestIdentityService->setSessionUser($sessionUser);

        self::assertSame($sessionUser, $this->requestIdentityService->getUserData());
        self::assertFalse($this->requestIdentityService->isAuthenticatedViaApi());
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Attribute\AuthorizedResource;
use SmolCms\Service\Core\Attribute\CorsEnabled;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\TestUtils\SimpleTestCase;

class HandlerMetadataTest extends SimpleTestCase
{
    private HandlerMetadata $handlerMetadata;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handlerMetadata = new HandlerMetadata();
    }

    public function testResolvesAuthenticatedAttributeValues(): void
    {
        $controller = new HandlerMetadataTest_Controller();

        $authenticated = $this->handlerMetadata->getAuthenticated($controller, 'protectedAction');

        self::assertInstanceOf(Authenticated::class, $authenticated);
        self::assertSame(AccessLevel::FELLOW, $authenticated->accessLevel);
        self::assertTrue($authenticated->apiEnabled);
        self::assertSame(AccessLevel::FELLOW, $this->handlerMetadata->getRequiredAccessLevel($controller, 'protectedAction'));
        self::assertTrue($this->handlerMetadata->isApiEnabled($controller, 'protectedAction'));
        self::assertFalse($this->handlerMetadata->isCorsEnabled($controller, 'protectedAction'));
    }

    public function testResolvesCorsEnabledAttributeIndependently(): void
    {
        $controller = new HandlerMetadataTest_Controller();

        self::assertTrue($this->handlerMetadata->isCorsEnabled($controller, 'corsAction'));
        self::assertSame(AccessLevel::NOVICE, $this->handlerMetadata->getRequiredAccessLevel($controller, 'corsAction'));
        self::assertTrue($this->handlerMetadata->isApiEnabled($controller, 'corsAction'));
    }

    public function testResolvesAuthorizedResourceAttribute(): void
    {
        $controller = new HandlerMetadataTest_Controller();

        $authorizedResource = $this->handlerMetadata->getAuthorizedResource($controller, 'resourceAction');

        self::assertInstanceOf(AuthorizedResource::class, $authorizedResource);
        self::assertSame('id', $authorizedResource->resourceIdParam);
        self::assertSame(HandlerMetadataTestPolicy::class, $authorizedResource->policy);
        self::assertSame(
            $authorizedResource,
            $this->handlerMetadata->getAuthorizedResource(HandlerMetadataTest_Controller::class, 'resourceAction'),
        );
    }

    public function testMemoisesResolvedAttributes(): void
    {
        $controller = new HandlerMetadataTest_Controller();

        $first = $this->handlerMetadata->getAuthenticated($controller, 'protectedAction');
        $second = $this->handlerMetadata->getAuthenticated($controller, 'protectedAction');

        self::assertSame($first, $second);
    }

    public function testReturnsEmptyMetadataForPlainAndMissingHandlers(): void
    {
        $controller = new HandlerMetadataTest_Controller();

        self::assertNull($this->handlerMetadata->getAuthenticated($controller, 'plainAction'));
        self::assertFalse($this->handlerMetadata->isApiEnabled($controller, 'plainAction'));
        self::assertFalse($this->handlerMetadata->isCorsEnabled($controller, 'plainAction'));
        self::assertNull($this->handlerMetadata->getAuthenticated($controller, 'missingAction'));
        self::assertFalse($this->handlerMetadata->isCorsEnabled($controller, 'missingAction'));
    }
}

class HandlerMetadataTest_Controller
{
    public function plainAction(): void
    {
    }

    #[Authenticated(AccessLevel::FELLOW, apiEnabled: true)]
    public function protectedAction(): void
    {
    }

    #[CorsEnabled]
    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function corsAction(): void
    {
    }

    #[AuthorizedResource(resourceIdParam: 'id', policy: HandlerMetadataTestPolicy::class)]
    public function resourceAction(): void
    {
    }
}

class HandlerMetadataTestPolicy
{
}

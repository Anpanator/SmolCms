<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use InvalidArgumentException;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Service\Core\ContextService;
use SmolCms\TestUtils\SimpleTestCase;

class ContextServiceTest extends SimpleTestCase
{
    private ContextService $contextService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->contextService = new ContextService();
    }

    public function testGetContext_ReturnsNullForUnsetKey(): void
    {
        self::assertNull($this->contextService->getContext(ContextKey::AUTHENTICATED_VIA_API));
    }

    public function testSetContext_StoresAndRetrievesValue(): void
    {
        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, true);
        self::assertTrue($this->contextService->getContext(ContextKey::AUTHENTICATED_VIA_API));
    }

    public function testSetContext_OverwritesPreviousValue(): void
    {
        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, true);
        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, false);
        self::assertFalse($this->contextService->getContext(ContextKey::AUTHENTICATED_VIA_API));
    }

    public function testSetContext_ThrowsOnTypeMismatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Type mismatch/');
        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, 'yes');
    }

    public function testSetContext_StoresNullValue(): void
    {
        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, null);
        self::assertNull($this->contextService->getContext(ContextKey::AUTHENTICATED_VIA_API));
    }
}

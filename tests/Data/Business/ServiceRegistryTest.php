<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Business;

use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Exception\ServiceConflictException;

class ServiceRegistryTest extends SimpleTestCase
{
    public function testAddService_throwsOnDuplicateKey(): void
    {
        $registry = new ServiceRegistry();
        $registry->addService('service', new \stdClass());

        $this->expectException(ServiceConflictException::class);
        $this->expectExceptionMessage('Service is already registered');
        $registry->addService('service', new \stdClass());
    }

    public function testFreeze_rejectsLaterAdditionsEvenForNewKeys(): void
    {
        $registry = new ServiceRegistry();
        $registry->addService('service', new \stdClass());
        $registry->freeze();

        self::assertTrue($registry->isFrozen());
        self::assertNotNull($registry->getService('service'));

        $this->expectException(ServiceConflictException::class);
        $registry->addService('late', new \stdClass());
    }

    public function testFreeze_isIdempotent(): void
    {
        $registry = new ServiceRegistry();
        $registry->freeze();
        $registry->freeze();

        self::assertTrue($registry->isFrozen());
    }
}

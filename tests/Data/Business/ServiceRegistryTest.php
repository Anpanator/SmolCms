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

    public function testAddService_allowsLazyRegistrationOfNewKeys(): void
    {
        $registry = new ServiceRegistry();
        $first = new \stdClass();
        $second = new \stdClass();

        $registry->addService('first', $first);
        self::assertSame($first, $registry->getService('first'));

        $registry->addService('second', $second);
        self::assertSame($second, $registry->getService('second'));
        self::assertSame(['first', 'second'], $registry->getServiceIdentifiers());
    }

    public function testGetService_returnsNullForUnknownKey(): void
    {
        $registry = new ServiceRegistry();

        self::assertNull($registry->getService('missing'));
        self::assertSame([], $registry->getServiceIdentifiers());
    }
}

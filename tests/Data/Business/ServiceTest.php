<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Business;

use Exception;
use InvalidArgumentException;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\Data\Business\Service;

class ServiceTest extends SimpleTestCase
{
    public function testConstruct_successWithIdentifierAndClassSet() {
        $service = new Service(
            identifier: 'something', class: Exception::class
        );
        self::assertNotNull($service);
    }

    public function testConstruct_defersClassExistenceCheckUntilResolution() {
        $service = new Service(
            identifier: 'something', class: 'SmolCms\\Test\\Data\\Business\\MissingServiceClass'
        );

        self::assertSame('SmolCms\\Test\\Data\\Business\\MissingServiceClass', $service->getClass());
    }

    public function testConstruct_successWithClassSetFromIdentifier() {
        $service = new Service(
            identifier: Exception::class
        );
        self::assertNotNull($service);
    }

    public function testConstruct_defersClassExistenceCheckForIdentifierClass() {
        $service = new Service(
            identifier: 'ID, BUT NOT A CLASS'
        );

        self::assertSame('ID, BUT NOT A CLASS', $service->getIdentifier());
        self::assertSame('ID, BUT NOT A CLASS', $service->getClass());
    }

    public function testConstruct_derivesIdentifierFromClassWhenOnlyClassIsGiven() {
        $service = new Service(class: Exception::class);

        self::assertSame(Exception::class, $service->getIdentifier());
        self::assertNull($service->getName());
    }

    public function testConstruct_derivesIdentifierFromClassAndInstanceName() {
        $service = new Service(class: Exception::class, name: 'secondary');

        self::assertSame(Exception::class . '.secondary', $service->getIdentifier());
        self::assertSame('secondary', $service->getName());
    }

    public function testIdentifierFor_buildsNamedInstanceKeys() {
        self::assertSame(Exception::class, Service::identifierFor(Exception::class));
        self::assertSame(Exception::class, Service::identifierFor(Exception::class, ''));
        self::assertSame(Exception::class . '.thumb', Service::identifierFor(Exception::class, 'thumb'));
    }

    public function testConstruct_keepsNamedAndPositionalParameters() {
        $service = new Service(
            identifier: 'configured',
            class: Exception::class,
            parameters: [0 => 'first', 'second' => 'second value'],
        );

        self::assertSame([0 => 'first', 'second' => 'second value'], $service->getParameters());
    }

    public function testConstruct_requiresIdentifierOrClass() {
        $this->expectException(InvalidArgumentException::class);
        new Service();
    }
}

<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Exception\AutowireException;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

class ServiceBuilderUnitTest extends SimpleTestCase
{
    private ServiceBuilder $serviceBuilder;
    #[Mock(CoreServiceConfiguration::class)]
    private CoreServiceConfiguration|MockObject $serviceConfiguration;
    #[Stub(ServiceRegistry::class)]
    private ServiceRegistry|MockObject $serviceRegistry;

    public function testGetService_success()
    {
        $this->serviceConfiguration
            ->expects($this->atLeastOnce())
            ->method('getServiceByIdentifier')
            ->seal();
        $result = $this->serviceBuilder->getService(TestClass::class);
        self::assertInstanceOf(TestClass::class, $result);
    }

    public function testGetService_nonExistingConfiguredClassThrowsClearException()
    {
        $serviceId = 'missingConfiguredClass';
        $missingClass = 'SmolCms\\Test\\Service\\Core\\MissingConfiguredClass';
        $this->serviceConfiguration
            ->expects($this->once())
            ->method('getServiceByIdentifier')
            ->with($serviceId)
            ->willReturn(new Service(identifier: $serviceId, class: $missingClass))
            ->seal();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Cannot find class to build: $missingClass");
        $this->serviceBuilder->getService($serviceId);
    }

    public function testGetService_nonExistingClassThrowsException()
    {
        $this->serviceConfiguration
            ->expects($this->atLeastOnce())
            ->method('getServiceByIdentifier')
            ->seal();
        $this->expectException(InvalidArgumentException::class);
        $this->serviceBuilder->getService('I AM NOT A CLASS');
    }

    public function testGetService_throwsAutowireExceptionWithScalarDependencyAndNoManualConfig()
    {
        $this->serviceConfiguration
            ->expects($this->atLeastOnce())
            ->method('getServiceByIdentifier')
            ->seal();
        $this->expectException(AutowireException::class);
        $this->serviceBuilder->getService(TestClassWithScalarDependencies::class);
    }

    public function testGetService_throwsAutowireExceptionWithUntypedDependencyAndNoManualConfig()
    {
        $this->serviceConfiguration
            ->expects($this->atLeastOnce())
            ->method('getServiceByIdentifier')
            ->seal();
        $this->expectException(AutowireException::class);
        $this->serviceBuilder->getService(TestClassWithUntypedDependencies::class);
    }


    public function testGetService_successWithConfiguration()
    {
        $serviceId = 'testService';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithOnlyScalarDependencies::class,
            parameters: [1234, 'I am a String']
        );
        $this->serviceConfiguration
            ->expects($this->atLeastOnce())
            ->method('getServiceByIdentifier')
            ->with($serviceId)
            ->willReturn($service)
            ->seal();

        $result = $this->serviceBuilder->getService($serviceId);
        self::assertInstanceOf(TestClassWithOnlyScalarDependencies::class, $result);
    }

    public function testGetService_successWithNestedDependenciesAndConfiguration()
    {
        $serviceId = 'TestClassWithScalarDependenciesService';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithScalarDependencies::class,
            parameters: ['TestClassService', 1234, 'plainString']
        );
        $serviceId2 = 'TestClassService';
        $service2 = new Service(
            identifier: $serviceId2,
            class: TestClass::class,
            // Note this parameter needs to be autowired, as we didn't configure it
            parameters: [AnotherTestClass::class]
        );
        $this->serviceConfiguration
            ->method('getServiceByIdentifier')
            ->willReturnMap(
                    [
                        [$serviceId, $service],
                        [$serviceId2, $service2]
                    ]
            )
            ->seal();

        $result = $this->serviceBuilder->getService($serviceId);
        self::assertInstanceOf(TestClassWithScalarDependencies::class, $result);
    }

    public function testGetService_requestingSameServiceTwiceWillOnlyInstantiateOnce()
    {
        $serviceId = 'TestClassWithScalarDependenciesService';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithScalarDependencies::class,
            parameters: ['TestClassService', 1234, 'plainString']
        );
        $serviceId2 = 'TestClassService';
        $service2 = new Service(
            identifier: $serviceId2,
            class: TestClass::class,
            // Note this parameter needs to be autowired, as we didn't configure it
            parameters: [AnotherTestClass::class]
        );
        $this->serviceConfiguration
            ->method('getServiceByIdentifier')
            ->willReturnMap(
                    [
                        [$serviceId, $service],
                        [$serviceId2, $service2]
                    ]
            )
            ->seal();

        $result = $this->serviceBuilder->getService($serviceId);
        self::assertInstanceOf(TestClassWithScalarDependencies::class, $result);
    }

    public function testGetService_successWithNamedParameters()
    {
        $serviceId = 'namedService';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithScalarDependencies::class,
            parameters: [
                'stringVal' => 'plainString',
                'testClass' => 'TestClassService',
                'intVal' => 1234,
            ],
        );
        $serviceId2 = 'TestClassService';
        $service2 = new Service(
            identifier: $serviceId2,
            class: TestClass::class,
            parameters: ['anotherTestClass' => AnotherTestClass::class],
        );
        $this->serviceConfiguration
            ->method('getServiceByIdentifier')
            ->willReturnMap([
                [$serviceId, $service],
                [$serviceId2, $service2],
            ])
            ->seal();

        $result = $this->serviceBuilder->getService($serviceId);

        self::assertInstanceOf(TestClassWithScalarDependencies::class, $result);
    }

    public function testGetService_throwsForUnknownNamedParameter()
    {
        $serviceId = 'unknownNamedParameter';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithOnlyScalarDependencies::class,
            parameters: ['doesNotExist' => 1234],
        );
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceByIdentifier')
            ->with($serviceId)
            ->willReturn($service)
            ->seal();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown named parameter 'doesNotExist'");
        $this->serviceBuilder->getService($serviceId);
    }

    public function testGetService_throwsWhenNamedAndPositionalParametersTargetTheSameArgument()
    {
        $serviceId = 'duplicateParameter';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithOnlyScalarDependencies::class,
            parameters: [
                0 => 1234,
                'someInt' => 5678,
                1 => 'plainString',
            ],
        );
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceByIdentifier')
            ->with($serviceId)
            ->willReturn($service)
            ->seal();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Parameter 'someInt' is configured twice");
        $this->serviceBuilder->getService($serviceId);
    }

    public function testGetService_throwsForPositionBeyondTheConstructor()
    {
        $serviceId = 'outOfRangeParameter';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithOnlyScalarDependencies::class,
            parameters: [1234, 'plainString', 'extra'],
        );
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceByIdentifier')
            ->with($serviceId)
            ->willReturn($service)
            ->seal();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Parameter position 2 is out of range');
        $this->serviceBuilder->getService($serviceId);
    }

    public function testGetService_autowiresUnconfiguredClassTypedParameter()
    {
        $serviceId = 'serviceWithAutowiredDependency';
        $service = new Service(identifier: $serviceId, class: TestClass::class);
        $this->serviceConfiguration
            ->method('getServiceByIdentifier')
            ->willReturnMap([[$serviceId, $service]])
            ->seal();

        $result = $this->serviceBuilder->getService($serviceId);

        self::assertInstanceOf(TestClass::class, $result);
        self::assertInstanceOf(AnotherTestClass::class, $result->anotherTestClass);
    }

    public function testGetService_keepsDefaultForUnconfiguredClassTypedParameter()
    {
        $serviceId = 'serviceWithDefaultDependency';
        $service = new Service(identifier: $serviceId, class: TestClassWithDefaultDependency::class);
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceByIdentifier')
            ->with($serviceId)
            ->willReturn($service)
            ->seal();

        $result = $this->serviceBuilder->getService($serviceId);

        self::assertInstanceOf(TestClassWithDefaultDependency::class, $result);
        self::assertNull($result->dependency);
    }

    public function testGetService_normalizesVariadicNamedArrayParameter()
    {
        $serviceId = 'variadicNamedArray';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithVariadicDependencies::class,
            parameters: ['prefix' => 'prefix', 'values' => ['a', 'b']],
        );
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceByIdentifier')
            ->with($serviceId)
            ->willReturn($service)
            ->seal();

        $result = $this->serviceBuilder->getService($serviceId);

        self::assertInstanceOf(TestClassWithVariadicDependencies::class, $result);
        self::assertSame('prefix', $result->prefix);
        self::assertSame(['a', 'b'], $result->values);
    }

    public function testGetService_normalizesVariadicNamedScalarParameter()
    {
        $serviceId = 'variadicNamedScalar';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithVariadicDependencies::class,
            parameters: ['prefix' => 'prefix', 'values' => 'only'],
        );
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceByIdentifier')
            ->with($serviceId)
            ->willReturn($service)
            ->seal();

        $result = $this->serviceBuilder->getService($serviceId);

        self::assertInstanceOf(TestClassWithVariadicDependencies::class, $result);
        self::assertSame(['only'], $result->values);
    }

    public function testGetService_collectsVariadicPositionalParameters()
    {
        $serviceId = 'variadicPositional';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithVariadicDependencies::class,
            parameters: [0 => 'prefix', 1 => 'a', 2 => 'b'],
        );
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceByIdentifier')
            ->with($serviceId)
            ->willReturn($service)
            ->seal();

        $result = $this->serviceBuilder->getService($serviceId);

        self::assertInstanceOf(TestClassWithVariadicDependencies::class, $result);
        self::assertSame('prefix', $result->prefix);
        self::assertSame(['a', 'b'], $result->values);
    }

    public function testGetService_throwsWhenVariadicParameterIsConfiguredTwice()
    {
        $serviceId = 'variadicDuplicate';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithVariadicDependencies::class,
            parameters: [0 => 'prefix', 1 => 'a', 'values' => ['b']],
        );
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceByIdentifier')
            ->with($serviceId)
            ->willReturn($service)
            ->seal();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Parameter 'values' is configured twice");
        $this->serviceBuilder->getService($serviceId);
    }

    public function testGetService_throwsWhenVariadicParameterIsConfiguredByNameAndPosition()
    {
        $serviceId = 'variadicNamedAndPositional';
        $service = new Service(
            identifier: $serviceId,
            class: TestClassWithVariadicDependencies::class,
            parameters: [0 => 'prefix', 2 => 'b', 'values' => ['a']],
        );
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceByIdentifier')
            ->with($serviceId)
            ->willReturn($service)
            ->seal();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "Variadic parameter 'values' is configured both by name and position"
        );
        $this->serviceBuilder->getService($serviceId);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->serviceBuilder = new ServiceBuilder($this->serviceConfiguration, $this->serviceRegistry);
    }
}


final class TestClass
{
    public function __construct(public readonly AnotherTestClass $anotherTestClass)
    {
    }
}

final class AnotherTestClass
{
}

final class TestClassWithDefaultDependency
{
    public function __construct(public readonly ?AnotherTestClass $dependency = null)
    {
    }
}

final class TestClassWithVariadicDependencies
{
    /** @var list<string> */
    public array $values;

    public function __construct(
        public readonly string $prefix,
        string ...$values,
    ) {
        $this->values = $values;
    }
}

final class TestClassWithScalarDependencies
{
    public function __construct(private TestClass $testClass, private int $intVal, private string $stringVal)
    {
    }
}

final class TestClassWithUntypedDependencies
{

    public function __construct(private AnotherTestClass $anotherTestClass, private $untypedValue)
    {
    }
}

final class TestClassWithOnlyScalarDependencies
{
    public function __construct(private int $someInt, private string $someString)
    {
    }
}
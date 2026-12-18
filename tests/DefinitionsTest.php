<?php

declare(strict_types=1);

namespace Kaly\Tests;

use AssertionError;
use Kaly\Di\Container;
use Kaly\Di\DefinitionException;
use Kaly\Di\Definitions;
use Kaly\Tests\Mocks\TestAltInterface;
use Kaly\Tests\Mocks\TestApp;
use Kaly\Tests\Mocks\TestExtendedApp;
use Kaly\Tests\Mocks\TestInterface;
use Kaly\Tests\Mocks\TestObject;
use Kaly\Tests\Mocks\TestObject2;
use Kaly\Tests\Mocks\TestObject5;
use PHPUnit\Framework\Attributes\RequiresSetting;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use ReflectionType;

abstract class DefinitionsTestAbstract {}

final class DefinitionsTestConcrete extends DefinitionsTestAbstract {}

class DefinitionsTestTechnicalParameterMock
{
    public function __construct(
        public string $__id,
    ) {}
}

class DefinitionsTest extends TestCase
{
    public function testConstructorRejectsLegacyDefinitionArrays(): void
    {
        $this->expectException(\TypeError::class);

        new Definitions(['service' => TestObject::class]);
    }

    public function testCreateRejectsLegacyDefinitionArrays(): void
    {
        $this->expectException(\TypeError::class);

        Definitions::create(['service' => TestObject::class]);
    }

    public function testCreateUsesExplicitRegistrations(): void
    {
        $def = Definitions::create()->bind(TestInterface::class, TestObject::class)->bind('app', TestObject::class);

        $this->assertTrue($def->has(TestInterface::class));
        $this->assertEquals(TestObject::class, $def->definitionFor(TestInterface::class));
        $this->assertEquals(TestObject::class, $def->definitionFor('app'));
        $this->assertNull($def->definitionFor('nonexistent'));
        $this->assertFalse($def->has('nonexistent'));
    }

    public function testMergeDefinitions(): void
    {
        $def1 = Definitions::create()->bind('obj', TestObject::class);
        $def2 = Definitions::create()->bind('obj2', TestObject2::class);

        $def1->parameter(TestObject5::class, 'v', 'provided_value');
        $def1->parameter(TestObject5::class, 'v3', 'retained');
        $def1->callback(TestObject::class, fn($obj) => $obj);

        // parameters and callbacks can come from multiple sources when their keys are disjoint
        $def2->parameter(TestObject5::class, 'v2', 'provided value');
        $def2->parameter(TestObject5::class, 'arr', []);

        $final = new Definitions();
        $final->merge($def1);
        $final->merge($def2);

        $this->assertTrue($final->has('obj'));
        $this->assertTrue($final->has('obj2'));
        $this->assertSame('provided_value', $final->parametersFor(TestObject5::class)['v']);
        $this->assertSame('provided value', $final->parametersFor(TestObject5::class)['v2']);
        $this->assertCount(1, $final->callbacksFor(TestObject::class));

        $instance = $final->createContainer()->get(TestObject5::class);
        $this->assertInstanceOf(TestObject5::class, $instance);
        $this->assertSame('provided_value', $instance->v);
        $this->assertSame('provided value', $instance->v2);
        $this->assertSame('retained', $instance->v3);
        $this->assertSame([], $instance->arr);
    }

    public function testMergeKeepsUnnamedCallbacksDistinct(): void
    {
        $callbackA = fn($obj) => $obj;
        $callbackB = fn($obj) => $obj;

        $def1 = Definitions::create()->callback(TestObject::class, $callbackA);
        $def2 = Definitions::create()->callback(TestObject::class, $callbackB);

        $def1->merge($def2);

        $callbacks = array_values($def1->callbacksFor(TestObject::class));
        $this->assertCount(2, $callbacks);
        $this->assertSame($callbackA, $callbacks[0]);
        $this->assertSame($callbackB, $callbacks[1]);
    }

    public function testDefaultsCompleteOnlyMissingParameters(): void
    {
        $definitions = Definitions::create()
            ->parameter(TestObject5::class, 'v', 'explicit')
            ->parameter(TestObject5::class, 'v2', null)
            ->defaults(TestObject5::class, v: 'default', v2: 'not replacing null', arr: ['default']);

        $this->assertSame(
            ['v' => 'explicit', 'v2' => null, 'arr' => ['default']],
            $definitions->parametersFor(TestObject5::class),
        );
    }

    public function testDefaultsUseNamedArguments(): void
    {
        $definitions = Definitions::create()->defaults(TestObject5::class, v: 'one', v2: 'two');

        $this->assertSame(['v' => 'one', 'v2' => 'two'], $definitions->parametersFor(TestObject5::class));
    }

    public function testConfigurationMethodSignatures(): void
    {
        $signatures = [
            'instance' => ['id', 'instance'],
            'factory' => ['id', 'factory'],
            'bind' => ['abstract', 'concrete', 'parameters'],
            'bindConvention' => ['from', 'to'],
            'parameters' => ['__id', 'params'],
            'defaults' => ['__id', 'params'],
            'rebind' => ['id', 'implementation'],
            'remove' => ['id'],
        ];

        foreach ($signatures as $method => $names) {
            $parameters = (new ReflectionMethod(Definitions::class, $method))->getParameters();
            $this->assertSame($names, array_map(static fn($parameter) => $parameter->getName(), $parameters), $method);
        }
        $this->assertFalse(method_exists(Definitions::class, 'set'));
        $this->assertFalse(method_exists(Definitions::class, 'get'));
        $this->assertFalse(method_exists(Definitions::class, 'lock'));
    }

    public function testNullIsNotAValidInstance(): void
    {
        $method = new ReflectionMethod(Definitions::class, 'instance');
        $type = $method->getParameters()[1]->getType();

        $this->assertInstanceOf(ReflectionType::class, $type);
        $this->assertFalse($type->allowsNull());
    }

    public function testExpand(): void
    {
        $def = Definitions::create();
        $def->factory('closure', fn(ContainerInterface $c): object => new TestObject());
        $def->bind('value', TestObject::class);
        $def->factory('service', fn(ContainerInterface $c): object => $c->get(TestObject::class));

        $container = new Container();

        $this->assertInstanceOf(TestObject::class, $def->expand('closure', $container));
        $this->assertEquals(TestObject::class, $def->expand('value', $container));
        $this->assertInstanceOf(TestObject::class, $def->expand('service', $container));
    }

    public function testBind(): void
    {
        $def = Definitions::create();
        $def->bind(TestInterface::class, TestObject::class);
        $this->assertTrue($def->has(TestInterface::class));
        $this->assertEquals(TestObject::class, $def->definitionFor(TestInterface::class));

        // Abstract classes can be bound too
        $def2 = Definitions::create();
        $def2->bind(DefinitionsTestAbstract::class, DefinitionsTestConcrete::class);
        $this->assertEquals(DefinitionsTestConcrete::class, $def2->definitionFor(DefinitionsTestAbstract::class));
    }

    public function testBindParametersAreTargetArgumentsRatherThanMethodNamedArguments(): void
    {
        $container = Definitions::create()->bind('service', DefinitionsTestTechnicalParameterMock::class, [
            '__id' => 'configured',
        ])->createContainer();

        $this->assertSame('configured', $container->get('service')->__id);
    }

    public function testContainerInterfaceCanBeUsedAsDefinitionId(): void
    {
        $def = Definitions::create();
        $def->bind(ContainerInterface::class, Container::class);

        $this->assertTrue($def->has(ContainerInterface::class));
        $this->assertSame(Container::class, $def->definitionFor(ContainerInterface::class));
    }

    public function testContainerInterfaceCanReceiveParametersAndCallbacks(): void
    {
        $def = Definitions::create();
        $callback = fn() => null;
        $def->parameter(ContainerInterface::class, 'x', 1);
        $def->callback(ContainerInterface::class, $callback);

        // Parameters and callbacks do not create a definition
        $this->assertFalse($def->has(ContainerInterface::class));
        $this->assertSame(['x' => 1], $def->parametersFor(ContainerInterface::class));
        $this->assertSame($callback, $def->callbacksFor(ContainerInterface::class)['#' . spl_object_id($callback)]);
    }

    public function testContainerInterfaceCanBeBoundToACompatibleClass(): void
    {
        $def = Definitions::create();
        $def->bind(ContainerInterface::class, Container::class);

        $this->assertTrue($def->has(ContainerInterface::class));
        $this->assertSame(Container::class, $def->definitionFor(ContainerInterface::class));
    }

    #[RequiresSetting('zend.assertions', '1')]
    public function testContainerInterfaceRejectsAnIncompatibleBinding(): void
    {
        $def = Definitions::create();

        $this->expectException(AssertionError::class);
        $def->bind(ContainerInterface::class, TestObject::class);
    }

    public function testServiceIdsListDefinitionsAndAliases(): void
    {
        $definitions = Definitions::create()
            ->bind('service', TestObject::class)
            ->instance('instance', new TestObject())
            ->alias('alias', 'service')
            ->parameter('configuration-only', 'key', 'value');

        $ids = $definitions->serviceIds();
        sort($ids);

        $this->assertSame(['alias', 'instance', 'service'], $ids);
    }

    public function testParameter(): void
    {
        $def = Definitions::create();
        $def->parameter(TestObject::class, 'key', 'value');
        $this->assertArrayHasKey('key', $def->parametersFor(TestObject::class));
        $this->assertEquals('value', $def->parametersFor(TestObject::class)['key']);
    }

    public function testParameters(): void
    {
        $def = Definitions::create();
        $def->parameters(TestObject::class, param1: 'value1', param2: 'value2');
        $this->assertArrayHasKey('param1', $def->parametersFor(TestObject::class));
        $this->assertArrayHasKey('param2', $def->parametersFor(TestObject::class));
        $this->assertEquals('value1', $def->parametersFor(TestObject::class)['param1']);
        $this->assertEquals('value2', $def->parametersFor(TestObject::class)['param2']);
    }

    public function testNamedParameterMethodsRejectPositionalValues(): void
    {
        $calls = [
            'parameters' => fn() => Definitions::create()->parameters(TestObject::class, 'value'),
            'defaults' => fn() => Definitions::create()->defaults(TestObject::class, 'value'),
        ];
        foreach ($calls as $method => $call) {
            try {
                $call();
                $this->fail("Expected {$method}() to reject a positional value");
            } catch (DefinitionException $e) {
                $this->assertStringContainsString('Configured parameters must use named arguments', $e->getMessage());
            }
        }
    }

    public function testAllParametersForGivesPriorityToId(): void
    {
        $def = Definitions::create();
        $def->parameter(TestObject::class, 'shared', 'class');
        $def->parameter(TestInterface::class, 'shared', 'id');
        $def->parameter(TestInterface::class, 'only', 'id');

        $all = $def->allParametersFor(TestObject::class, TestInterface::class);
        $this->assertSame('id', $all['shared']);
        $this->assertSame('id', $all['only']);

        // When class and id are the same, parameters are returned once
        $same = $def->allParametersFor(TestObject::class, TestObject::class);
        $this->assertSame('class', $same['shared']);
    }

    /**
     * A binding target may spell the concrete class differently
     * (class_alias(), case variant): its configured parameters still apply.
     * Precedence: the target spelling over the declared class name, and the
     * service id over both.
     */
    public function testAllParametersForIncludesTheTargetSpelling(): void
    {
        $def = Definitions::create();
        $def->parameter(TestObject::class, 'shared', 'declared');
        $def->parameter('WorkerAlias', 'shared', 'target');
        $def->parameter(TestInterface::class, 'shared', 'id');

        // Target spelling over the declared class name
        $byTarget = $def->allParametersFor(TestObject::class, 'custom', 'WorkerAlias');
        $this->assertSame('target', $byTarget['shared']);

        // Service id over the target spelling
        $byId = $def->allParametersFor(TestObject::class, TestInterface::class, 'WorkerAlias');
        $this->assertSame('id', $byId['shared']);

        // A repeated key keeps its most specific position: the id wins even
        // when it names the declared class
        $declaredId = $def->allParametersFor(TestObject::class, TestObject::class, 'WorkerAlias');
        $this->assertSame('declared', $declaredId['shared']);

        // A target equal to the class or the id adds no lookup key
        $same = $def->allParametersFor(TestObject::class, TestInterface::class, TestObject::class);
        $this->assertSame('id', $same['shared']);
    }

    public function testRepeatedParameterOwnersKeepTheirMostSpecificPosition(): void
    {
        $definitions = Definitions::create()
            ->parameters(TestObject::class, first: 1, shared: 'class')
            ->parameters('target', second: 2, shared: 'target')
            ->parameters('service', third: 3, shared: 'id');

        // Key order determines the order in which configured closures execute.
        $this->assertSame(
            ['first' => 1, 'shared' => 'id', 'second' => 2, 'third' => 3],
            $definitions->allParametersFor(TestObject::class, '\\service', '\\target'),
        );
        $this->assertSame(
            ['second' => 2, 'shared' => 'class', 'first' => 1],
            $definitions->allParametersFor(TestObject::class, '\\' . TestObject::class, 'target'),
        );
    }

    public function testCallback(): void
    {
        $def = Definitions::create();
        $callback1 = fn(): null => null;
        $callback2 = fn(): null => null;
        $def->callback(TestObject::class, $callback1);
        $def->callback(TestObject::class, $callback2, 'test');

        $callbacks = $def->callbacksFor(TestObject::class);
        $this->assertCount(2, $callbacks);
        $this->assertContains($callback1, $callbacks);
        $this->assertSame($callback2, $callbacks['test']);
    }

    public function testNamedCallbackCanBeOverwritten(): void
    {
        $def = Definitions::create();
        $def->callback(TestObject::class, fn() => null, 'named');
        $overwrite = fn() => null;
        $def->callback(TestObject::class, $overwrite, 'named');

        $this->assertCount(1, $def->callbacksFor(TestObject::class));
        $this->assertSame($overwrite, $def->callbacksFor(TestObject::class)['named']);
    }

    public function testDefinitionsRemainMutableAfterCreatingAContainer(): void
    {
        $def = Definitions::create()->bind('first', TestObject::class);
        $firstContainer = $def->createContainer();

        $def->bind('second', TestObject2::class);
        $secondContainer = $def->createContainer();

        $this->assertTrue($firstContainer->has('first'));
        $this->assertFalse($firstContainer->has('second'));
        $this->assertTrue($secondContainer->has('first'));
        $this->assertTrue($secondContainer->has('second'));
    }

    public function testCreateContainer(): void
    {
        $def = Definitions::create();
        $def->bind('test', TestObject::class);
        $container = $def->createContainer();

        $this->assertInstanceOf(Container::class, $container);
        $this->assertTrue($container->has('test'));
        $this->assertFalse($def->has('missing'));
    }

    public function testCallbacksForClass(): void
    {
        $def = Definitions::create();
        $parentCallback = fn($obj) => $obj;
        $childCallback = fn($obj) => $obj;

        $def->callback(TestApp::class, $parentCallback);
        $def->callback(TestExtendedApp::class, $childCallback);

        $callbacks = $def->callbacksForClass(TestExtendedApp::class);

        $this->assertCount(2, $callbacks);
        $this->assertSame($parentCallback, $callbacks[0]);
        $this->assertSame($childCallback, $callbacks[1]);
    }

    public function testDefinitionsAndParametersCanBeInspectedIndividually(): void
    {
        $def = Definitions::create();
        $def->bind('z', TestObject::class);
        $def->bind('a', TestObject::class);
        $this->assertSame(TestObject::class, $def->definitionFor('z'));
        $this->assertSame(TestObject::class, $def->definitionFor('a'));

        $def->parameter('z', 'z', 'z');
        $def->parameter('a', 'a', 'a');
        $this->assertSame(['z' => 'z'], $def->parametersFor('z'));
        $this->assertSame(['a' => 'a'], $def->parametersFor('a'));
    }

    public function testAltInterfaceCanBeRegisteredAsObject(): void
    {
        $obj = new TestObject5('v', 'v2', []);
        $def = Definitions::create()->instance(TestAltInterface::class, $obj)->instance(TestObject5::class, $obj);

        $this->assertTrue($def->has(TestAltInterface::class));
        $this->assertSame($obj, $def->definitionFor(TestAltInterface::class));
        $this->assertSame($obj, $def->definitionFor(TestObject5::class));
    }
}

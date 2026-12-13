<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Kaly\Di\CircularReferenceException;
use Kaly\Di\Container;
use Kaly\Di\ContainerException;
use Kaly\Di\Deferred;
use Kaly\Di\DefinitionException;
use Kaly\Di\Definitions;
use Kaly\Di\Injector;
use Kaly\Di\ReferenceNotFoundException;
use Kaly\Di\UnresolvableParameterException;
use Kaly\Tests\Mocks\TestAlternativeObject;
use Kaly\Tests\Mocks\TestAmbiguousArg;
use Kaly\Tests\Mocks\TestAmbiguousDefaultArg;
use Kaly\Tests\Mocks\TestContainerAware;
use Kaly\Tests\Mocks\TestInterface;
use Kaly\Tests\Mocks\TestNestedLeaf;
use Kaly\Tests\Mocks\TestNestedMiddle;
use Kaly\Tests\Mocks\TestNestedRoot;
use Kaly\Tests\Mocks\TestObject;
use Kaly\Tests\Mocks\TestObjectA;
use Kaly\Tests\Mocks\TestObjectB;
use Kaly\Tests\Mocks\TestOptionalDeps;
use Kaly\Tests\Mocks\TestOptionalUnbuildable;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Executable specification of the public resolution contract.
 *
 * These are user-visible invariants: they must keep holding regardless of any
 * internal refactoring. If one of them has to change, it is an intentional
 * behavioral change, not an implementation detail.
 */
class ContractTest extends TestCase
{
    public function testGetReturnsTheSameSharedInstance(): void
    {
        $di = new Container();

        $first = $di->get(TestObject::class);
        $second = $di->get(TestObject::class);

        $this->assertSame($first, $second);
    }

    public function testMakeReturnsFreshInstancesAndDoesNotPopulateTheCache(): void
    {
        $container = new Container();
        $injector = new Injector($container);

        $first = $injector->make(TestObject::class);
        $second = $injector->make(TestObject::class);

        $this->assertNotSame($first, $second);
        $this->assertNotSame($first, $container->get(TestObject::class));
    }

    public function testMissingScalarThrows(): void
    {
        $di = new Container();

        $this->expectException(UnresolvableParameterException::class);
        $this->expectExceptionMessage('apiKey');
        $di->get(TestNestedLeaf::class);
    }

    public function testMissingInterfaceIsNotAvailableAndGetThrowsNotFound(): void
    {
        $di = new Container();

        $this->assertFalse($di->has(TestInterface::class));
        $this->expectException(ReferenceNotFoundException::class);
        $di->get(TestInterface::class);
    }

    public function testContainerInterfaceIsNotSelfRegistered(): void
    {
        $di = new Container();

        $this->assertFalse($di->has(ContainerInterface::class));

        try {
            $di->get(ContainerInterface::class);
            $this->fail('Expected a ReferenceNotFoundException');
        } catch (ReferenceNotFoundException $e) {
            $this->assertStringContainsString(ContainerInterface::class, $e->getMessage());
        }
    }

    public function testContainerInterfaceIsAnOrdinaryExplicitId(): void
    {
        $other = new Container();
        $di = new Container(Definitions::create()->instance(ContainerInterface::class, $other));

        $this->assertTrue($di->has(ContainerInterface::class));
        $this->assertSame($other, $di->get(ContainerInterface::class));
        $this->assertNotSame($di, $di->get(ContainerInterface::class));
    }

    public function testInjectorReceivesTheCurrentContainer(): void
    {
        $di = new Container();

        $injector = $di->get(Injector::class);

        $this->assertInstanceOf(Injector::class, $injector);
        $this->assertSame($injector, $di->get(Injector::class));
        $this->assertSame($di, $injector->invoke(fn(ContainerInterface $c): ContainerInterface => $c));
    }

    public function testAClassReceivesTheCurrentContainer(): void
    {
        $di = new Container();

        $aware = $di->get(TestContainerAware::class);

        $this->assertSame($di, $aware->container);
    }

    public function testExplicitContainerInterfaceDefinitionWinsOverTheResolver(): void
    {
        $other = new Container();
        $di = new Container(Definitions::create()->instance(ContainerInterface::class, $other));

        $aware = $di->get(TestContainerAware::class);

        $this->assertSame($other, $aware->container);
    }

    public function testInjectorCanBeDefinedExplicitly(): void
    {
        $customInjector = new Injector(new Container());
        $di = new Container(Definitions::create()->instance(Injector::class, $customInjector));

        $this->assertSame($customInjector, $di->get(Injector::class));
    }

    public function testBoundInterfaceIsResolvable(): void
    {
        $di = new Container(Definitions::create()->bind(TestInterface::class, TestObject::class));

        $instance = $di->get(TestInterface::class);

        $this->assertInstanceOf(TestInterface::class, $instance);
        $this->assertInstanceOf(TestObject::class, $instance);
    }

    /**
     * bind() means "build this concrete class for this id", not "alias that entry".
     */
    public function testBindIsNotAnAlias(): void
    {
        $di = new Container(Definitions::create()->bind(TestInterface::class, TestObject::class));

        $byId = $di->get(TestInterface::class);
        $byClass = $di->get(TestObject::class);

        $this->assertInstanceOf(TestObject::class, $byId);
        $this->assertInstanceOf(TestObject::class, $byClass);
        $this->assertNotSame($byId, $byClass);
    }

    /**
     * bind() maps an id to a class name and builds that class; it never
     * delegates to a factory registered for the concrete class. This is the
     * documented pitfall: use alias() when the factory should be shared.
     */
    public function testBindDoesNotUseTheFactoryRegisteredForTheConcreteClass(): void
    {
        $calls = 0;
        $di = new Container(
            Definitions::create()
                ->factory(TestObject::class, function () use (&$calls): TestObject {
                    $calls++;
                    return new TestObject();
                })
                ->bind(TestInterface::class, TestObject::class),
        );

        $byInterface = $di->get(TestInterface::class);
        $this->assertSame(0, $calls, 'The binding must build the class itself');

        $byClass = $di->get(TestObject::class);
        $this->assertSame(1, $calls, 'Only the concrete id uses the factory');
        $this->assertNotSame($byInterface, $byClass);
    }

    public function testDefinitionsCannotBeAccidentallyOverridden(): void
    {
        $app = Definitions::create()->bind(TestInterface::class, TestObject::class);

        $overlay = Definitions::create()->bind(TestInterface::class, TestAlternativeObject::class);

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('rebind');

        $app->merge($overlay);
    }

    public function testExistingDefinitionCanBeExplicitlyRebound(): void
    {
        $definitions = Definitions::create()
            ->bind(TestInterface::class, TestObject::class)
            ->rebind(TestInterface::class, TestAlternativeObject::class);

        $container = $definitions->createContainer();

        $this->assertInstanceOf(TestAlternativeObject::class, $container->get(TestInterface::class));
    }

    public function testAFactoryCanDelegateToAnotherService(): void
    {
        $di =
            new Container(Definitions::create()->factory(TestInterface::class, fn(
                ContainerInterface $c,
            ): object => $c->get(TestObject::class)));

        $this->assertSame($di->get(TestInterface::class), $di->get(TestObject::class));
    }

    public function testANewContainerHasAFreshServiceCache(): void
    {
        $definitions = new Definitions();
        $first = new Container($definitions);
        $second = new Container($definitions);

        // Shared within a container...
        $this->assertSame($first->get(TestObject::class), $first->get(TestObject::class));
        // ...but rebuilt for another container.
        $this->assertNotSame($first->get(TestObject::class), $second->get(TestObject::class));
    }

    public function testAnObjectInDefinitionsIsReusedAcrossContainers(): void
    {
        $object = new TestObject();
        $definitions = Definitions::create()->instance(TestObject::class, $object);

        $first = new Container($definitions);
        $second = new Container($definitions);

        $this->assertSame($object, $first->get(TestObject::class));
        $this->assertSame($object, $second->get(TestObject::class));
    }

    public function testAFactoryInDefinitionsIsFreshPerContainer(): void
    {
        $definitions = Definitions::create()->factory(TestObject::class, fn(): TestObject => new TestObject());

        $first = new Container($definitions);
        $second = new Container($definitions);

        $this->assertSame($first->get(TestObject::class), $first->get(TestObject::class));
        $this->assertNotSame($first->get(TestObject::class), $second->get(TestObject::class));
    }

    public function testNestedUnresolvableParameterPreservesTheCause(): void
    {
        $di = new Container();

        try {
            $di->get(TestNestedMiddle::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            // The immediate parameter is reported, not the leaf's one
            $this->assertSame('leaf', $e->getParameterName());
            $this->assertStringContainsString(TestNestedMiddle::class, $e->getMessage());
            $this->assertStringContainsString('cannot resolve parameter: `leaf`', $e->getMessage());

            $path = (string) $e->getResolutionPath();
            $this->assertStringContainsString(TestNestedMiddle::class . '::$leaf', $path);
            $this->assertStringContainsString(TestNestedLeaf::class . '::$apiKey', $path);

            $previous = $e->getPrevious();
            if (!$previous instanceof UnresolvableParameterException) {
                $this->fail('Expected the previous exception to be an UnresolvableParameterException');
            }
            $this->assertSame('leaf', $previous->getParameterName());
            $this->assertStringContainsString(TestNestedLeaf::class, (string) $previous->getResolutionPath());
        }
    }

    public function testDeeplyNestedUnresolvableParameterPreservesEveryCause(): void
    {
        $di = new Container();

        try {
            $di->get(TestNestedRoot::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $chain = $this->exceptionChain($e);

            $this->assertCount(6, $chain);
            $this->assertSame('middle', $e->getParameterName());
            $this->assertStringContainsString(TestNestedRoot::class, $chain[0]->getMessage());
            $this->assertStringContainsString('cannot resolve parameter: `middle`', $chain[0]->getMessage());
            $this->assertStringContainsString(TestNestedMiddle::class, $chain[2]->getMessage());
            $this->assertStringContainsString(TestNestedLeaf::class, $chain[4]->getMessage());
            $this->assertStringContainsString('Cannot resolve required parameter', $chain[5]->getMessage());
            // The root diagnosis is also exposed once in the outer message.
            $this->assertStringContainsString('Cannot resolve required parameter', $chain[0]->getMessage());
            $this->assertStringContainsString('No value was provided for this parameter', $chain[0]->getMessage());

            $path = (string) $e->getResolutionPath();
            $this->assertStringContainsString(TestNestedRoot::class . '::$middle', $path);
            $this->assertStringContainsString(TestNestedMiddle::class . '::$leaf', $path);
            $this->assertStringContainsString(TestNestedLeaf::class . '::$apiKey', $path);
            $this->assertStringContainsString('Path:', $e->getMessage());
        }
    }

    public function testDeferredConfiguredParameterPreservesTheOuterPath(): void
    {
        $definitions = Definitions::create()->parameter(TestNestedRoot::class, 'middle', new Deferred(
            fn(ContainerInterface $c) => $c->get(TestNestedMiddle::class),
        ));
        $di = new Container($definitions);

        try {
            $di->get(TestNestedRoot::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            // The configured parameter is reported, not the nested leaf one
            $this->assertSame('middle', $e->getParameterName());
            $this->assertSame(TestNestedRoot::class, $e->getObjectId());
            $this->assertStringContainsString('cannot resolve parameter: `middle`', $e->getMessage());

            $path = (string) $e->getResolutionPath();
            $this->assertStringContainsString(TestNestedRoot::class . '::$middle', $path);
            $this->assertStringContainsString(TestNestedMiddle::class . '::$leaf', $path);
            $this->assertStringContainsString(TestNestedLeaf::class . '::$apiKey', $path);
            $this->assertStringContainsString('Path:', $e->getMessage());
        }
    }

    /**
     * A union parameter with several available candidates is ambiguous. The
     * enriched top message names the frame and exposes the ambiguity detail
     * (parameter and competing candidates) as its root diagnosis, once.
     */
    public function testAmbiguityDiagnosticSurvivesContainerEnrichment(): void
    {
        $di = new Container();

        try {
            $di->get(TestAmbiguousArg::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $this->assertSame('v', $e->getParameterName());
            $this->assertStringContainsString('cannot resolve parameter: `v`', $e->getMessage());
            $this->assertStringContainsString('ambiguous', $e->getMessage());
            $this->assertStringContainsString('`' . TestObject::class . '`', $e->getMessage());
            $this->assertStringContainsString('`' . TestObjectB::class . '`', $e->getMessage());
            $this->assertStringContainsString('Provide an explicit argument', $e->getMessage());
            $this->assertSame(1, substr_count($e->getMessage(), 'ambiguous'));
        }
    }

    /**
     * A default value never disambiguates a union: two available candidates
     * stay a composition error, exactly like a required union.
     */
    public function testAnAmbiguousUnionWithADefaultStillFails(): void
    {
        $di = new Container();

        $this->expectException(UnresolvableParameterException::class);
        $this->expectExceptionMessage('v');
        $di->get(TestAmbiguousDefaultArg::class);
    }

    public function testNestedCircularReferenceReportsTheChain(): void
    {
        $di = new Container();

        try {
            $di->get(TestObjectA::class);
            $this->fail('Expected a CircularReferenceException');
        } catch (CircularReferenceException $e) {
            $this->assertStringContainsString(TestObjectA::class, $e->getMessage());
            $this->assertStringContainsString(TestObjectB::class, $e->getMessage());
        }
    }

    public function testFactoryExceptionInsideADependencyIsWrappedWithTheCause(): void
    {
        $di = new Container(Definitions::create()->factory(
            TestNestedMiddle::class,
            fn(): object => throw new LogicException('factory boom'),
        ));

        try {
            $di->get(TestNestedRoot::class);
            $this->fail('Expected a ContainerException');
        } catch (ContainerException $e) {
            $this->assertStringContainsString(TestNestedMiddle::class, $e->getMessage());
            $this->assertInstanceOf(LogicException::class, $e->getPrevious());
        }
    }

    /**
     * A nullable default is a fallback, not a preference for null: an
     * autowirable dependency is injected, an unavailable one falls back.
     */
    public function testOptionalDependencyIsAutowiredWhenAvailable(): void
    {
        $inst = (new Container())->get(TestOptionalDeps::class);

        $this->assertInstanceOf(TestObject::class, $inst->object);
        $this->assertNull($inst->interface);
    }

    public function testAConfiguredNullKeepsAnOptionalDependencyEmpty(): void
    {
        $di = new Container(Definitions::create()->parameter(TestOptionalDeps::class, 'object', null));

        $this->assertNull($di->get(TestOptionalDeps::class)->object);
    }

    public function testAnOptionalDependencyThatCannotBeBuiltDoesNotFallBackToNull(): void
    {
        $this->expectException(UnresolvableParameterException::class);
        (new Container())->get(TestOptionalUnbuildable::class);
    }

    /**
     * @return list<\Throwable>
     */
    private function exceptionChain(\Throwable $e): array
    {
        $chain = [];
        while ($e !== null) {
            $chain[] = $e;
            $e = $e->getPrevious();
        }

        return $chain;
    }
}

<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Kaly\Di\CircularReferenceException;
use Kaly\Di\Container;
use Kaly\Di\ContainerException;
use Kaly\Di\Definitions;
use Kaly\Di\Injector;
use Kaly\Di\ReferenceNotFoundException;
use Kaly\Di\UnresolvableParameterException;
use Kaly\Tests\Mocks\TestAlternativeObject;
use Kaly\Tests\Mocks\TestInterface;
use Kaly\Tests\Mocks\TestObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Characterization tests for the locate-then-resolve path used by the
 * container and internal parameter resolution.
 */
class ResolutionOnceTest extends TestCase
{
    public function testAliasesOfContainerInternalsAreNotAutowirable(): void
    {
        $container = new Container();
        foreach ([Container::class, Definitions::class] as $class) {
            $alias = 'ResolutionOnceAliasOf' . (new \ReflectionClass($class))->getShortName();
            if (!class_exists($alias, false)) {
                class_alias($class, $alias);
            }
            $this->assertFalse($container->has($alias));
            $this->assertFalse($container->has('\\' . strtolower($alias)));
        }
    }

    public function testNullableMissingDependencyFallsBackToNull(): void
    {
        $consumer = (new Container())->get(ResolutionOnceNullableConsumer::class);

        $this->assertNull($consumer->dependency);
    }

    public function testNullableAvailableDependencyPropagatesFactoryFailure(): void
    {
        $calls = 0;
        $failure = new RuntimeException('factory exploded');
        $definitions = Definitions::create()->factory(TestInterface::class, static function () use (
            &$calls,
            $failure,
        ): object {
            $calls++;
            throw $failure;
        });
        $container = $definitions->createContainer();

        $this->assertTrue($container->has(TestInterface::class));
        try {
            $container->get(ResolutionOnceNullableConsumer::class);
            $this->fail('A failing factory must not fall back to null');
        } catch (ContainerException $e) {
            $this->assertSame($failure, $e->getPrevious());
            $this->assertStringContainsString('factory exploded', $e->getMessage());
        }
        $this->assertSame(1, $calls);
    }

    public function testAliasSharesTargetIdentityAndRunsCallbacksOnce(): void
    {
        $calls = 0;
        $definitions = Definitions::create()
            ->bind(TestInterface::class, TestObject::class)
            ->alias('alias', TestInterface::class)
            ->callback(TestObject::class, function (TestObject $instance) use (&$calls): void {
                $calls++;
                $instance->setVal('configured');
            });
        $container = $definitions->createContainer();

        $direct = $container->get(TestInterface::class);
        $this->assertTrue($container->has('alias'));
        $this->assertSame($direct, $container->get('alias'));
        $this->assertTrue($container->has('alias'));
        $this->assertSame($direct, $container->get('alias'));
        $this->assertSame($direct, $container->get('\\alias'));
        $this->assertSame('configured', $direct->getVal());
        $this->assertSame(1, $calls);
    }

    public function testExplicitIdsTakePriorityOverCachedCanonicalInstance(): void
    {
        require_once __DIR__ . '/fixtures/CanonicalAliasGlobals.php';
        $class = \GlobalCanonicalAliasImplementation::class;
        $alias = 'ResolutionOnceGlobalAlias';
        if (!class_exists($alias, false)) {
            class_alias($class, $alias);
        }
        $custom = new TestObject();
        $container = Definitions::create()
            ->instance($alias, $custom)
            ->instance(strtolower($class), $custom)
            ->createContainer();

        $canonical = $container->get($class);
        $this->assertNotSame($custom, $canonical);
        $this->assertSame($custom, $container->get('\\' . $alias));
        $this->assertSame($custom, $container->get(strtolower($class)));
        $this->assertSame($canonical, $container->get(strtoupper($alias)));
    }

    public function testMissingAndCircularAliasesKeepDistinctErrors(): void
    {
        $missing = Definitions::create()->alias('alias', 'missing')->createContainer();

        $this->assertFalse($missing->has('alias'));
        try {
            $missing->get('alias');
            $this->fail('A missing alias target must be reported as not found');
        } catch (ReferenceNotFoundException $e) {
            $this->assertStringContainsString('`alias`', $e->getMessage());
        }

        require_once __DIR__ . '/fixtures/CanonicalAliasGlobals.php';
        $cyclic = Definitions::create()
            ->alias(\GlobalCanonicalAliasInterface::class, 'globalcanonicalaliasinterface')
            ->createContainer();

        $this->assertTrue($cyclic->has(\GlobalCanonicalAliasInterface::class));
        try {
            $cyclic->get(\GlobalCanonicalAliasInterface::class);
            $this->fail('A circular alias must be reported as a circular reference');
        } catch (CircularReferenceException $e) {
            $this->assertStringContainsString('Circular reference', $e->getMessage());
        }
    }

    public function testAmbiguousUnionDoesNotConstructCandidates(): void
    {
        $calls = 0;
        $definitions = Definitions::create()
            ->factory(TestObject::class, static function () use (&$calls): object {
                $calls++;
                return new TestObject();
            })
            ->factory(TestAlternativeObject::class, static function () use (&$calls): object {
                $calls++;
                return new TestAlternativeObject();
            });
        $container = $definitions->createContainer();

        try {
            $container->get(ResolutionOnceUnionConsumer::class);
            $this->fail('An ambiguous union must not guess a candidate');
        } catch (UnresolvableParameterException $e) {
            $this->assertStringContainsString('ambiguous', $e->getMessage());
        }
        $this->assertSame(0, $calls);
    }

    public function testExternalPsr11ContainerBehaviorIsUnchanged(): void
    {
        $instance = new TestObject();
        $external = new class($instance) implements ContainerInterface {
            /** @var list<string> */
            public array $hasCalls = [];

            /** @var list<string> */
            public array $getCalls = [];

            public function __construct(
                private TestObject $instance,
            ) {}

            public function get(string $id): mixed
            {
                $this->getCalls[] = $id;
                return $this->instance;
            }

            public function has(string $id): bool
            {
                $this->hasCalls[] = $id;
                return $id === TestInterface::class;
            }
        };
        $injector = new Injector($external);

        $resolved = $injector->invoke(static fn(TestInterface $dependency): TestInterface => $dependency);

        $this->assertSame($instance, $resolved);
        $this->assertSame([TestInterface::class], $external->hasCalls);
        $this->assertSame([TestInterface::class], $external->getCalls);
    }

    public function testLateLoadedClassIsNotNegativelyCached(): void
    {
        $class = 'KalyLateLoadedResolutionOnce\\LateLoadedResolutionOnceClass';
        $container = new Container();

        $this->assertFalse($container->has($class));
        $loader = static function (string $name) use ($class): void {
            if ($name === $class) {
                require __DIR__ . '/fixtures/LateLoadedResolutionOnceClass.php';
            }
        };
        spl_autoload_register($loader);

        try {
            $this->assertTrue($container->has($class));
            $this->assertInstanceOf($class, $container->get($class));
        } finally {
            spl_autoload_unregister($loader);
        }
    }
}

final class ResolutionOnceNullableConsumer
{
    public function __construct(
        public ?TestInterface $dependency,
    ) {}
}

final class ResolutionOnceUnionConsumer
{
    public function __construct(
        public TestObject|TestAlternativeObject $dependency,
    ) {}
}

<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Kaly\Di\Container;
use Kaly\Di\ContainerException;
use Kaly\Di\Definitions;
use Kaly\Di\Injector;
use Kaly\Di\UnresolvableParameterException;
use Kaly\Tests\Mocks\TestAbstractConsumer;
use Kaly\Tests\Mocks\TestAlternativeObject;
use Kaly\Tests\Mocks\TestApp;
use Kaly\Tests\Mocks\TestAppState;
use Kaly\Tests\Mocks\TestContainerResolvingConsumer;
use Kaly\Tests\Mocks\TestEnumConsumer;
use Kaly\Tests\Mocks\TestInterface;
use Kaly\Tests\Mocks\TestInterfaceConsumer;
use Kaly\Tests\Mocks\TestMissingTypeController;
use Kaly\Tests\Mocks\TestNestedLeaf;
use Kaly\Tests\Mocks\TestNestedMiddle;
use Kaly\Tests\Mocks\TestNestedRoot;
use Kaly\Tests\Mocks\TestObject;
use Kaly\Tests\Mocks\TestOptionalMissingTypeConsumer;
use Kaly\Tests\Mocks\TestRequiredScalarConsumer;
use Kaly\Tests\Mocks\TestUnionMissingTypeConsumer;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Regression tests for the DX-013 and DX-016 diagnosis failures: the
 * exception message alone must say what went wrong, where, and what to
 * inspect next.
 */
class ActionableDiagnosticsTest extends TestCase
{
    /**
     * DX-013: a type that is not a loadable class or interface (a class file
     * without its namespace under a PSR-4 root) must be told apart from a
     * merely unbound one, and the declaring constructor must be named.
     */
    public function testMissingClassTypeIsDiagnosedWithItsDeclaringClass(): void
    {
        $injector = new Injector(new Container());

        try {
            $injector->make(TestMissingTypeController::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $this->assertStringContainsString(
                'Cannot resolve required parameter #0 ($postsRepository) of '
                . TestMissingTypeController::class
                . '::__construct() of type Kaly\Tests\Mocks\PostsRepository.',
                $e->getMessage(),
            );
            $this->assertStringContainsString('is not a loadable class or interface', $e->getMessage());
            $this->assertStringContainsString(
                'Check its namespace and the Composer autoload configuration',
                $e->getMessage(),
            );
        }
    }

    /**
     * The developer-facing message is the outer exception's: the actionable
     * diagnosis must appear there, once, not only in getPrevious().
     */
    public function testMissingClassTypeDiagnosisIsInTheOuterMessage(): void
    {
        try {
            (new Container())->get(TestMissingTypeController::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $this->assertStringContainsString('cannot resolve parameter: `postsRepository`', $e->getMessage());
            $this->assertStringContainsString('is not a loadable class or interface', $e->getMessage());
            $this->assertStringContainsString(
                'Check its namespace and the Composer autoload configuration',
                $e->getMessage(),
            );
            $this->assertStringContainsString(TestMissingTypeController::class . '::__construct()', $e->getMessage());
            $this->assertSame(1, substr_count($e->getMessage(), 'is not a loadable class or interface'));
        }
    }

    /**
     * Nested resolution: the outer message keeps the structured path and
     * exposes the leaf diagnosis once.
     */
    public function testNestedDiagnosisIsInTheOuterMessageWithThePath(): void
    {
        try {
            (new Container())->get(TestNestedRoot::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $expectedPath =
                TestNestedRoot::class
                . '::$middle -> '
                . TestNestedMiddle::class
                . '::$leaf -> '
                . TestNestedLeaf::class
                . '::$apiKey';
            $this->assertSame($expectedPath, $e->getResolutionPath());
            $this->assertStringContainsString('Path: ' . $expectedPath, $e->getMessage());
            $this->assertStringContainsString('cannot resolve parameter: `middle`', $e->getMessage());
            $this->assertStringContainsString(
                'Cannot resolve required parameter #0 ($apiKey) of '
                . TestNestedLeaf::class
                . '::__construct() of type string.',
                $e->getMessage(),
            );
            $this->assertStringContainsString('No value was provided for this parameter', $e->getMessage());
            $this->assertSame(1, substr_count($e->getMessage(), 'No value was provided for this parameter'));
        }
    }

    /**
     * The diagnostic lookup must never replace the resolution exception:
     * with a strict PSR-11 container (has() === false, nothing loaded), a
     * throwing autoloader for the missing type still surfaces as
     * UnresolvableParameterException, with the lookup failure as previous.
     */
    public function testThrowingAutoloaderDuringDiagnosisKeepsTheUnresolvableException(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);
        $loader = static function (string $class): void {
            if ($class === 'Kaly\Tests\Mocks\PostsRepository') {
                throw new RuntimeException('autoload boom');
            }
        };
        spl_autoload_register($loader);

        try {
            (new Injector($container))->make(TestMissingTypeController::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $this->assertSame('postsRepository', $e->getParameterName());
            $this->assertStringContainsString(
                TestMissingTypeController::class . '::__construct() of type Kaly\Tests\Mocks\PostsRepository.',
                $e->getMessage(),
            );
            // No loadability guidance: the lookup itself failed.
            $this->assertStringNotContainsString('is not a loadable class or interface', $e->getMessage());
            $previous = $e->getPrevious();
            $this->assertInstanceOf(RuntimeException::class, $previous);
            $this->assertSame('autoload boom', $previous->getMessage());
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    public function testUnboundInterfaceIsDiagnosed(): void
    {
        try {
            (new Container())->get(TestInterfaceConsumer::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $this->assertStringContainsString(TestInterface::class, $e->getMessage());
            $this->assertStringContainsString('interface with no implementation bound', $e->getMessage());
            $this->assertStringContainsString('Bind one explicitly in the container', $e->getMessage());
        }
    }

    public function testUnboundAbstractClassIsDiagnosed(): void
    {
        try {
            (new Container())->get(TestAbstractConsumer::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $this->assertStringContainsString('abstract class with no concrete binding', $e->getMessage());
            $this->assertStringContainsString('Bind a concrete implementation in the container', $e->getMessage());
        }
    }

    public function testUnresolvedScalarIsDiagnosed(): void
    {
        try {
            (new Container())->get(TestRequiredScalarConsumer::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $this->assertStringContainsString(
                TestRequiredScalarConsumer::class . '::__construct() of type string.',
                $e->getMessage(),
            );
            $this->assertStringContainsString('No value was provided for this parameter', $e->getMessage());
            $this->assertStringContainsString('configure it with the container', $e->getMessage());
        }
    }

    public function testEnumTypeIsDiagnosed(): void
    {
        try {
            (new Container())->get(TestEnumConsumer::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $this->assertStringContainsString('is an enum: it cannot be built by the container', $e->getMessage());
        }
    }

    public function testInternalClassCannotBeAutoWiredIsDiagnosed(): void
    {
        $injector = new Injector(new Container());

        try {
            $injector->invoke(static fn(PDO $pdo): PDO => $pdo);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $this->assertStringContainsString('internal class and is never auto-wired', $e->getMessage());
        }
    }

    /**
     * Union types must not go through the loadability check: no single
     * candidate can be blamed.
     */
    public function testUnionTypeIsNotDiagnosedAsLoadable(): void
    {
        try {
            (new Container())->get(TestUnionMissingTypeConsumer::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $this->assertStringContainsString(
                TestUnionMissingTypeConsumer::class . '::__construct()',
                $e->getMessage(),
            );
            $this->assertStringNotContainsString('is not a loadable class or interface', $e->getMessage());
        }
    }

    /**
     * The nullable/defaulted twin of DX-013 keeps its value: only the
     * failing path was diagnosed, resolution semantics are unchanged.
     */
    public function testNullableMissingTypeStillReceivesItsDefault(): void
    {
        $instance = (new Container())->get(TestOptionalMissingTypeConsumer::class);

        $this->assertInstanceOf(TestOptionalMissingTypeConsumer::class, $instance);
        $this->assertNull($instance->postsRepository);
    }

    /**
     * An explicitly registered id is never rejected for not naming a
     * loadable class.
     */
    public function testExplicitCustomIdIsNotRejected(): void
    {
        $app = new TestApp();
        $container = new Container(Definitions::create()->instance('custom-thing', $app));

        $this->assertSame($app, $container->get('custom-thing'));
    }

    /**
     * DX-016: `static fn(App $app)` registered as a factory. PHP's own
     * TypeError already says the container was given where App was
     * expected; the wrapper must propagate that original message (and the
     * exception itself) instead of hiding it behind a bare class name.
     * The factory contract itself is documented on Definitions::factory().
     */
    public function testFactoryExpectingAnotherServicePropagatesTheTypeError(): void
    {
        $container = new Container(Definitions::create()->factory(
            TestInterface::class,
            static fn(TestApp $app): TestAlternativeObject => new TestAlternativeObject(),
        ));

        try {
            $container->get(TestInterface::class);
            $this->fail('Expected a ContainerException');
        } catch (ContainerException $e) {
            $this->assertStringContainsString(
                'Unable to create object `' . TestInterface::class . '`, threw exception: `TypeError`:',
                $e->getMessage(),
            );
            $this->assertStringContainsString(
                'Argument #1 ($app) must be of type Kaly\Tests\Mocks\TestApp, Kaly\Di\Container given',
                $e->getMessage(),
            );
            $this->assertInstanceOf(\TypeError::class, $e->getPrevious());
            $this->assertStringContainsString((string) $e->getPrevious()?->getMessage(), $e->getMessage());
        }
    }

    public function testFactoryExceptionPreservesTypeAndMessage(): void
    {
        $failure = new RuntimeException('template dir missing');
        $container = new Container(Definitions::create()->factory(TestInterface::class, static function () use (
            $failure,
        ): TestAlternativeObject {
            throw $failure;
        }));

        try {
            $container->get(TestInterface::class);
            $this->fail('Expected a ContainerException');
        } catch (ContainerException $e) {
            $this->assertStringContainsString(
                'threw exception: `RuntimeException`: template dir missing',
                $e->getMessage(),
            );
            $this->assertSame($failure, $e->getPrevious());
        }
    }

    /**
     * A nested resolution failure keeps its own wrapper (existing
     * contract): the root cause message appears exactly once, in the
     * preserved inner diagnostic.
     */
    public function testNestedFactoryFailureIsPreservedWithoutDuplication(): void
    {
        $container = new Container(Definitions::create()
            ->factory('inner', static function (): TestAlternativeObject {
                throw new RuntimeException('boom');
            })
            ->factory('outer', static fn(ContainerInterface $c): object => $c->get('inner')));

        try {
            $container->get('outer');
            $this->fail('Expected a ContainerException');
        } catch (ContainerException $e) {
            $this->assertSame(
                'Unable to create object `inner`, threw exception: `RuntimeException`: boom',
                $e->getMessage(),
            );
            $this->assertInstanceOf(RuntimeException::class, $e->getPrevious());
        }
    }

    /**
     * When a constructor failure wraps an already-wrapped nested failure,
     * the outer diagnostic names the root cause once instead of embedding
     * the whole inner message.
     */
    public function testConstructorNestedFailureNamesTheRootCauseOnce(): void
    {
        $container = new Container(Definitions::create()->factory('inner', static function (): TestAlternativeObject {
            throw new RuntimeException('boom');
        }));

        try {
            $container->get(TestContainerResolvingConsumer::class);
            $this->fail('Expected a ContainerException');
        } catch (ContainerException $e) {
            $this->assertStringContainsString('caused by `RuntimeException`: boom', $e->getMessage());
            $this->assertSame(1, substr_count($e->getMessage(), 'boom'));
            $this->assertStringNotContainsString('Unable to create object `inner`', $e->getMessage());
        }
    }

    /**
     * The documented recipe: type the factory parameter as the concrete
     * container, fetch registered state with `$c->get(...)` and use the
     * returned service.
     */
    public function testFactoryCanFetchRegisteredStateFromTheContainer(): void
    {
        $definitions = Definitions::create()
            ->instance(TestAppState::class, new TestAppState(debug: true))
            ->factory(TestInterface::class, static function (Container $c): TestObject {
                $service = new TestObject();
                $service->setVal($c->get(TestAppState::class)->isDebug() ? 'debug' : 'prod');
                return $service;
            });
        $container = new Container($definitions);

        $service = $container->get(TestInterface::class);

        $this->assertInstanceOf(TestObject::class, $service);
        $this->assertSame('debug', $service->getVal());
    }
}

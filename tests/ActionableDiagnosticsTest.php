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
use Kaly\Tests\Mocks\TestContainerResolvingConsumer;
use Kaly\Tests\Mocks\TestEnumConsumer;
use Kaly\Tests\Mocks\TestInterface;
use Kaly\Tests\Mocks\TestInterfaceConsumer;
use Kaly\Tests\Mocks\TestMissingTypeController;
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
    private static function chainMessages(\Throwable $e): string
    {
        $messages = [];
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $messages[] = $current->getMessage();
        }
        return implode("\n", $messages);
    }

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

    public function testMissingClassTypeDiagnosisSurvivesTheContainerChain(): void
    {
        try {
            (new Container())->get(TestMissingTypeController::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $chain = self::chainMessages($e);
            $this->assertStringContainsString('cannot resolve parameter: `postsRepository`', $chain);
            $this->assertStringContainsString('is not a loadable class or interface', $chain);
            $this->assertStringContainsString(TestMissingTypeController::class . '::__construct()', $chain);
        }
    }

    public function testUnboundInterfaceIsDiagnosed(): void
    {
        try {
            (new Container())->get(TestInterfaceConsumer::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $chain = self::chainMessages($e);
            $this->assertStringContainsString(TestInterface::class, $chain);
            $this->assertStringContainsString('interface with no implementation bound', $chain);
            $this->assertStringContainsString('Bind one explicitly', $chain);
        }
    }

    public function testUnboundAbstractClassIsDiagnosed(): void
    {
        try {
            (new Container())->get(TestAbstractConsumer::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $chain = self::chainMessages($e);
            $this->assertStringContainsString('abstract class with no concrete binding', $chain);
            $this->assertStringContainsString('Bind a concrete class', $chain);
        }
    }

    public function testUnresolvedScalarIsDiagnosed(): void
    {
        try {
            (new Container())->get(TestRequiredScalarConsumer::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $chain = self::chainMessages($e);
            $this->assertStringContainsString(
                TestRequiredScalarConsumer::class . '::__construct() of type string.',
                $chain,
            );
            $this->assertStringContainsString('No value was provided for this parameter', $chain);
            $this->assertStringContainsString('parameters()', $chain);
        }
    }

    public function testEnumTypeIsDiagnosed(): void
    {
        try {
            (new Container())->get(TestEnumConsumer::class);
            $this->fail('Expected an UnresolvableParameterException');
        } catch (UnresolvableParameterException $e) {
            $this->assertStringContainsString(
                'is an enum: it cannot be built by the container',
                self::chainMessages($e),
            );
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
            $chain = self::chainMessages($e);
            $this->assertStringContainsString(TestUnionMissingTypeConsumer::class . '::__construct()', $chain);
            $this->assertStringNotContainsString('is not a loadable class or interface', $chain);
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
        $container = new Container(Definitions::create()->set('custom-thing', $app));

        $this->assertSame($app, $container->get('custom-thing'));
    }

    /**
     * DX-016: `static fn(App $app)` registered as a factory. Factories are
     * called with the container as their only argument and are not
     * autowired; the diagnostic must say so, and keep the original error.
     */
    public function testFactoryExpectingAnotherServiceIsDiagnosed(): void
    {
        $container = new Container(Definitions::create()->set(
            TestInterface::class,
            static fn(TestApp $app): TestAlternativeObject => new TestAlternativeObject(),
        ));

        try {
            $container->get(TestInterface::class);
            $this->fail('Expected a ContainerException');
        } catch (ContainerException $e) {
            $this->assertStringContainsString(
                'The factory registered for `'
                . TestInterface::class
                . '` cannot be called with the container'
                . ' as its only argument: its parameter #1 ($app) expects `Kaly\Tests\Mocks\TestApp`',
                $e->getMessage(),
            );
            $this->assertStringContainsString(
                'factories are called with the container as their only argument and their parameters are not autowired',
                $e->getMessage(),
            );
            $this->assertStringContainsString(
                'must be of type Kaly\Tests\Mocks\TestApp, Kaly\Di\Container given',
                $e->getMessage(),
            );
            $this->assertInstanceOf(\TypeError::class, $e->getPrevious());
        }
    }

    /**
     * A TypeError raised by code inside the factory must not be mistaken
     * for the invocation itself.
     */
    public function testFactoryTypeErrorFromInsideKeepsNoCallHint(): void
    {
        $container =
            new Container(Definitions::create()->set(TestInterface::class, static function (ContainerInterface $c): TestAlternativeObject {
                throw new \TypeError('inner type error');
            }));

        try {
            $container->get(TestInterface::class);
            $this->fail('Expected a ContainerException');
        } catch (ContainerException $e) {
            $this->assertStringContainsString('threw exception: `TypeError`: inner type error', $e->getMessage());
            $this->assertStringNotContainsString('cannot be called with the container', $e->getMessage());
            $this->assertInstanceOf(\TypeError::class, $e->getPrevious());
        }
    }

    public function testFactoryExceptionPreservesTypeAndMessage(): void
    {
        $failure = new RuntimeException('template dir missing');
        $container = new Container(Definitions::create()->set(TestInterface::class, static function () use (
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
        $container = new Container(Definitions::create()->set('inner', static function (): TestAlternativeObject {
            throw new RuntimeException('boom');
        })->set('outer', static fn(ContainerInterface $c): object => $c->get('inner')));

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
        $container = new Container(Definitions::create()->set('inner', static function (): TestAlternativeObject {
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
     * The documented recipe: type the factory parameter as the container
     * and fetch registered state with `$c->get(...)`.
     */
    public function testFactoryCanFetchRegisteredStateFromTheContainer(): void
    {
        $app = new TestApp();
        $container = new Container(Definitions::create()->set(TestApp::class, $app)->set(
            TestInterface::class,
            static fn(Container $c): TestAlternativeObject => new TestAlternativeObject(),
        ));

        $this->assertInstanceOf(TestAlternativeObject::class, $container->get(TestInterface::class));
    }
}

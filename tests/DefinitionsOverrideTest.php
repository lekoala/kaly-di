<?php

declare(strict_types=1);

namespace Kaly\Tests;

use AssertionError;
use Kaly\Di\DefinitionException;
use Kaly\Di\Definitions;
use Kaly\Tests\Mocks\TestAlternativeObject;
use Kaly\Tests\Mocks\TestInterface;
use Kaly\Tests\Mocks\TestObject;
use Kaly\Tests\Mocks\TestObject2;
use Kaly\Tests\Mocks\TestObject6;
use PHPUnit\Framework\Attributes\RequiresSetting;
use PHPUnit\Framework\TestCase;

/**
 * Contract for additive composition and intentional replacement.
 *
 * Service definitions are additive by default: a duplicate id fails fast.
 * rebind(), or remove() followed by a fresh registration, deliberately replaces a definition.
 */
class DefinitionsOverrideTest extends TestCase
{
    public function testBindRejectsADuplicateCustomId(): void
    {
        $def = Definitions::create()->bind('service', TestObject::class);

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('rebind');
        $def->bind('service', TestObject2::class);
    }

    public function testBindRejectsExistingDefinition(): void
    {
        $def = Definitions::create()->bind(TestInterface::class, TestObject::class);

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('rebind');
        $def->bind(TestInterface::class, TestAlternativeObject::class);
    }

    public function testRegistrationsCannotSilentlyReplaceEachOther(): void
    {
        try {
            Definitions::create()
                ->instance(TestInterface::class, new TestObject())
                ->bind(TestInterface::class, TestAlternativeObject::class);
            $this->fail('bind() must reject an id already registered with instance()');
        } catch (DefinitionException $e) {
            $this->assertStringContainsString('rebind', $e->getMessage());
        }

        try {
            Definitions::create()
                ->factory(TestInterface::class, static fn(): TestObject => new TestObject())
                ->bind(TestInterface::class, TestAlternativeObject::class);
            $this->fail('bind() must reject an id already registered with factory()');
        } catch (DefinitionException $e) {
            $this->assertStringContainsString('rebind', $e->getMessage());
        }
    }

    public function testRebindReplacesExistingDefinition(): void
    {
        $def = Definitions::create()
            ->bind(TestInterface::class, TestObject::class)
            ->rebind(TestInterface::class, TestAlternativeObject::class);

        $this->assertSame(TestAlternativeObject::class, $def->definitionFor(TestInterface::class));
    }

    public function testRebindKeepsConfigurationByDefault(): void
    {
        $callback = static fn(TestInterface $service) => $service->setVal('configured');
        $definitions = Definitions::create()->bind(TestInterface::class, TestObject6::class, [
            'v' => 'initial',
        ])->callback(TestInterface::class, $callback)->rebind(TestInterface::class, TestObject::class);

        $this->assertSame(['v' => 'initial'], $definitions->parametersFor(TestInterface::class));
        $this->assertSame([$callback], array_values($definitions->callbacksFor(TestInterface::class)));
    }

    public function testRebindCanReplaceACustomIdBinding(): void
    {
        $definitions = Definitions::create()
            ->bind('mailer', TestObject::class)
            ->rebind('mailer', TestAlternativeObject::class);

        $this->assertSame(TestAlternativeObject::class, $definitions->definitionFor('mailer'));
    }

    public function testRebindRequiresExistingDefinition(): void
    {
        $def = Definitions::create();

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('no existing definition');
        $def->rebind('mailer', TestObject::class);
    }

    #[RequiresSetting('zend.assertions', '1')]
    public function testRebindRejectsIncompatibleClassStringWhenIdIsAnInterface(): void
    {
        $def = Definitions::create()->bind(TestInterface::class, TestObject::class);

        $this->expectException(AssertionError::class);
        $def->rebind(TestInterface::class, TestObject2::class);
    }

    #[RequiresSetting('zend.assertions', '1')]
    public function testRebindRejectsIncompatibleObjectWhenIdIsAnInterface(): void
    {
        $def = Definitions::create()->bind(TestInterface::class, TestObject::class);

        $this->expectException(AssertionError::class);
        $def->rebind(TestInterface::class, new TestObject2('v'));
    }

    public function testAFactoryReplacementUsesRemoveThenFactory(): void
    {
        $replacement = static fn(): TestAlternativeObject => new TestAlternativeObject();
        $def = Definitions::create()
            ->factory('service', static fn(): TestObject => new TestObject())
            ->remove('service')
            ->factory('service', $replacement);

        $this->assertSame($replacement, $def->definitionFor('service'));
    }

    public function testRebindRejectsRemovedPositionalOptions(): void
    {
        $definitions = Definitions::create()->instance('service', new TestObject());

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('no longer accepts expected or resetConfiguration');

        $definitions->rebind('service', new TestObject(), null, true);
    }

    public function testRebindWithAClosureUsesItAsTheServiceInstance(): void
    {
        $closure = static fn(): string => 'service value';
        $def = Definitions::create()
            ->instance('closure-service', static fn(): string => 'old')
            ->rebind('closure-service', $closure);

        $this->assertSame($closure, $def->definitionFor('closure-service'));
    }

    public function testRemoveDeletesOwnedConfiguration(): void
    {
        $def = Definitions::create()
            ->bind('service', TestObject::class)
            ->parameter('service', 'v', 'value')
            ->callback('service', static fn() => null)
            ->remove('service');

        $this->assertFalse($def->has('service'));
        $this->assertSame([], $def->parametersFor('service'));
        $this->assertSame([], $def->callbacksFor('service'));
    }

    public function testRemoveRejectsAnUnknownId(): void
    {
        $this->expectException(DefinitionException::class);
        Definitions::create()->remove('missing');
    }

    public function testMergeRejectsConflictingDefinition(): void
    {
        $base = Definitions::create()->bind('mailer', TestObject::class);
        $incoming = Definitions::create()->bind('mailer', TestObject2::class);

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('rebind');
        $base->merge($incoming);
    }

    public function testMergeRejectsEvenIdenticalDuplicateDefinition(): void
    {
        $base = Definitions::create()->bind('mailer', TestObject::class);
        $incoming = Definitions::create()->bind('mailer', TestObject::class);

        $this->expectException(DefinitionException::class);
        $base->merge($incoming);
    }

    public function testMergeRejectsAParameterNameCollision(): void
    {
        $base = Definitions::create()->parameter('service', 'port', 1);
        $incoming = Definitions::create()->parameter('service', 'port', 1);

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('Parameters already defined');
        $base->merge($incoming);
    }

    public function testMergeAllowsComplementaryParameters(): void
    {
        $base = Definitions::create()->parameter('service', 'host', 'localhost');
        $incoming = Definitions::create()->parameter('service', 'port', 1);

        $base->merge($incoming);

        $this->assertSame(['host' => 'localhost', 'port' => 1], $base->parametersFor('service'));
    }

    public function testMergeRejectsANamedCallbackCollision(): void
    {
        $base = Definitions::create()->callback('service', static fn() => null, 'boot');
        $incoming = Definitions::create()->callback('service', static fn() => null, 'boot');

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('Callbacks already defined');
        $base->merge($incoming);
    }

    public function testMergeRejectsADuplicateConventionSource(): void
    {
        $from = 'App\\{module}\\Domain\\{name}';
        $base = Definitions::create()->bindConvention($from, 'App\\{module}\\Infrastructure\\{name}');
        $incoming = Definitions::create()->bindConvention($from, 'App\\{module}\\Infrastructure\\{name}');

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('Conventions already defined');
        $base->merge($incoming);
    }

    public function testFailedMergeLeavesDefinitionsUnchanged(): void
    {
        $base = Definitions::create()->bind('existing', TestObject::class);
        $base->parameter('existing', 'p', 1);
        $base->callback('existing', fn() => null);

        $incoming = Definitions::create()
            ->bind('new-service', TestObject2::class)
            ->bind('existing', TestAlternativeObject::class)
            ->parameter('existing', 'p2', 2)
            ->callback('existing', fn() => null);

        try {
            $base->merge($incoming);
            $this->fail('A conflicting merge must throw');
        } catch (DefinitionException $e) {
            $this->assertStringContainsString('rebind', $e->getMessage());
        }

        $this->assertFalse($base->has('new-service'));
        $this->assertSame(TestObject::class, $base->definitionFor('existing'));
        $this->assertArrayNotHasKey('p2', $base->parametersFor('existing'));
        $this->assertCount(1, $base->callbacksFor('existing'));
    }

    public function testMergeStillCombinesDisjointDefinitions(): void
    {
        $base = Definitions::create()->bind('a', TestObject::class);
        $incoming = Definitions::create()->bind('b', TestObject2::class);

        $base->merge($incoming);

        $this->assertTrue($base->has('a'));
        $this->assertTrue($base->has('b'));
        $this->assertSame(TestObject::class, $base->definitionFor('a'));
        $this->assertSame(TestObject2::class, $base->definitionFor('b'));
    }

    public function testMergeIsFluent(): void
    {
        $base = Definitions::create();

        $result = $base->merge(Definitions::create()->bind('a', TestObject::class));

        $this->assertSame($base, $result);
        $this->assertTrue($base->has('a'));
    }

    public function testRebindCanReplaceAnInstanceWithAnotherInstance(): void
    {
        $first = new TestAlternativeObject();
        $second = new TestAlternativeObject();
        $def = Definitions::create()->instance('alternative', $first)->rebind('alternative', $second);

        $this->assertSame($second, $def->definitionFor('alternative'));
    }

    public function testRebindDoesNotAutoloadWhenAssertionsAreDisabled(): void
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'zend.assertions=-1', __DIR__ . '/fixtures/rebind_assertions_disabled.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $this->assertSame(0, $exitCode, (string) $stderr);
        $this->assertSame("ok\n", $stdout);
        $this->assertSame('', $stderr);
    }
}

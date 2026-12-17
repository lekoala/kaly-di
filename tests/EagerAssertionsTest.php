<?php

declare(strict_types=1);

namespace Kaly\Tests;

use AssertionError;
use Kaly\Di\ContainerException;
use Kaly\Di\DefinitionException;
use Kaly\Di\Definitions;
use Kaly\Tests\Mocks\TestInterface;
use PHPUnit\Framework\Attributes\RequiresSetting;
use PHPUnit\Framework\TestCase;
use stdClass;

final class EagerAssertionsTest extends TestCase
{
    public function testConstructorRejectsExtraArguments(): void
    {
        $this->expectException(DefinitionException::class);
        new Definitions(false, true);
    }

    public function testCreateRejectsExtraArguments(): void
    {
        $this->expectException(DefinitionException::class);
        Definitions::create(false, true);
    }

    public function testOptOutAvoidsAutoloadDuringRegistrationAndMerge(): void
    {
        $attempts = [];
        $loader = static function (string $class) use (&$attempts): void {
            if (str_starts_with($class, 'EagerFixture\\')) {
                $attempts[] = $class;
            }
        };
        spl_autoload_register($loader, true, true);
        try {
            $module = (new Definitions(eagerAssertions: false))
                ->bind('EagerFixture\\Contract', 'EagerFixture\\Missing')
                ->rebind('EagerFixture\\Contract', 'EagerFixture\\Other')
                ->instance('EagerFixture\\Instance', new stdClass())
                ->factory('EagerFixture\\Factory', static fn(): object => new stdClass())
                ->alias('EagerFixture\\Alias', 'EagerFixture\\Contract')
                ->parameter('EagerFixture\\Contract', 'name', 'value')
                ->defaults('EagerFixture\\Contract', count: 2)
                ->callback('EagerFixture\\Contract', static function (): void {});
            $recipient = Definitions::create()->merge($module);
            $this->assertTrue($recipient->has('EagerFixture\\Contract'));
            $this->assertSame([], $attempts);
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    #[RequiresSetting('zend.assertions', '1')]
    public function testMergePreservesBothPolicies(): void
    {
        $strict = new Definitions();
        $lazy = Definitions::create(eagerAssertions: false);
        $lazy->merge($strict)->bind('one', 'EagerFixture\\One');
        $strict->merge($lazy);
        $lazy->bind('two', 'EagerFixture\\Two');

        $this->expectException(AssertionError::class);
        $strict->bind('three', 'EagerFixture\\Three');
    }

    public function testExplicitOptInFollowsPhpAssertions(): void
    {
        $definitions = Definitions::create(eagerAssertions: true);
        if ((int) ini_get('zend.assertions') === 1) {
            $this->expectException(AssertionError::class);
        }
        $definitions->bind('app', 'EagerFixture\Missing');
        $this->assertTrue($definitions->has('app'));
    }

    public function testOptOutStillRejectsPositionalParameters(): void
    {
        $definitions = new Definitions(eagerAssertions: false);
        $this->expectException(DefinitionException::class);
        $definitions->bind('app', stdClass::class, [1]);
    }

    public function testMergeStillRejectsDuplicateServices(): void
    {
        $lazy = Definitions::create(eagerAssertions: false)->instance('app', new stdClass());
        $this->expectException(DefinitionException::class);
        $lazy->merge(Definitions::create()->instance('app', new stdClass()));
    }

    public function testIncompatibleBindingStillFailsAtResolution(): void
    {
        $container = Definitions::create(eagerAssertions: false)
            ->bind(TestInterface::class, stdClass::class)
            ->createContainer();
        $this->expectException(DefinitionException::class);
        $container->get(TestInterface::class);
    }

    public function testMissingClassStillFailsAtResolution(): void
    {
        $container = Definitions::create(eagerAssertions: false)
            ->bind('app', 'EagerFixture\\Missing')
            ->createContainer();
        $this->expectException(ContainerException::class);
        $container->get('app');
    }
}

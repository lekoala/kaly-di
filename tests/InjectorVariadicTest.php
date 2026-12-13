<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Kaly\Di\Container;
use Kaly\Di\Deferred;
use Kaly\Di\Injector;
use PHPUnit\Framework\TestCase;

class InjectorNamedArgumentsMock
{
    public function __construct(
        public string $class,
    ) {}
}

class InjectorDeferredConsumer
{
    public function __construct(
        public Deferred $deferred,
    ) {}
}

class InjectorVariadicTest extends TestCase
{
    public function testVariadicTechnicalNamesKeepApplicationNamedArgumentsAvailable(): void
    {
        $injector = new Injector(new Container());

        $this->assertSame('active', $injector->make(InjectorNamedArgumentsMock::class, class: 'active')->class);
        $this->assertSame('handler', $injector->invoke(
            static fn(string $callable): string => $callable,
            callable: 'handler',
        ));
    }

    public function testDeferredIsAnOrdinaryValueForTheInjector(): void
    {
        $deferred = new Deferred(static fn() => 'resolved by container configuration only');
        $injector = new Injector(new Container());

        $this->assertSame($deferred, $injector->make(InjectorDeferredConsumer::class, deferred: $deferred)->deferred);
    }
}

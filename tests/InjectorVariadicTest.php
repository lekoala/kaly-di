<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Closure;
use Kaly\Di\Container;
use Kaly\Di\Injector;
use PHPUnit\Framework\TestCase;

class InjectorNamedArgumentsMock
{
    public function __construct(
        public string $class,
    ) {}
}

class InjectorClosureConsumer
{
    public function __construct(
        public Closure $closure,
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

    public function testAClosureIsAnOrdinaryValueForTheInjector(): void
    {
        $closure = static fn(): string => 'not evaluated';
        $injector = new Injector(new Container());

        $this->assertSame($closure, $injector->make(InjectorClosureConsumer::class, closure: $closure)->closure);
    }
}

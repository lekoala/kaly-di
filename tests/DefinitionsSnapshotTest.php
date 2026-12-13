<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Kaly\Di\Container;
use Kaly\Di\Definitions;
use Kaly\Tests\Mocks\TestObject;
use Kaly\Tests\Mocks\TestObject2;
use PHPUnit\Framework\TestCase;

class DefinitionsSnapshotTest extends TestCase
{
    public function testContainerConstructorTakesAConfigurationSnapshot(): void
    {
        $definitions = Definitions::create()->bind('service', TestObject::class);
        $first = new Container($definitions);

        $definitions->bind('other', TestObject2::class);
        $second = new Container($definitions);

        $this->assertTrue($first->has('service'));
        $this->assertFalse($first->has('other'));
        $this->assertTrue($second->has('service'));
        $this->assertTrue($second->has('other'));
    }

    public function testParametersArePartOfTheSnapshot(): void
    {
        $definitions = Definitions::create()->parameter(TestObject2::class, 'v', 'first');
        $first = $definitions->createContainer();

        $definitions->parameter(TestObject2::class, 'v', 'second');
        $second = $definitions->createContainer();

        $this->assertSame('first', $first->get(TestObject2::class)->v);
        $this->assertSame('second', $second->get(TestObject2::class)->v);
    }

    public function testInstancesAreSharedAcrossSnapshotsRatherThanCloned(): void
    {
        $instance = new TestObject();
        $definitions = Definitions::create()->instance('service', $instance);

        $this->assertSame($instance, $definitions->createContainer()->get('service'));
        $this->assertSame($instance, $definitions->createContainer()->get('service'));
    }

    public function testEachSnapshotConfiguresASharedInstance(): void
    {
        $instance = new TestObject();
        $calls = 0;
        $definitions = Definitions::create()
            ->instance('service', $instance)
            ->callback(TestObject::class, static function () use (&$calls): void {
                $calls++;
            });

        $this->assertSame($instance, $definitions->createContainer()->get('service'));
        $this->assertSame($instance, $definitions->createContainer()->get('service'));
        $this->assertSame(2, $calls);
    }

    public function testLockingIsNoLongerPartOfTheApi(): void
    {
        $this->assertFalse(method_exists(Definitions::class, 'lock'));
        $this->assertFalse(method_exists(Definitions::class, 'isLocked'));
    }
}

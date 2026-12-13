<?php

declare(strict_types=1);

namespace Kaly\Tests;

use InvalidArgumentException;
use Kaly\Di\Container;
use Kaly\Di\Injector;
use Kaly\Di\Reflection;
use Kaly\Tests\Mocks\ReflTestMock;
use Kaly\Tests\Mocks\ReflTestMockInterface1;
use Kaly\Tests\Mocks\ReflTestMockInterface2;
use Kaly\Tests\Mocks\TestAmbiguousArg;
use Kaly\Tests\Mocks\TestInterface;
use Kaly\Tests\Mocks\TestObject;
use Kaly\Tests\Mocks\TestUnionClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use RuntimeException;
use stdClass;

trait ReflectionTestTrait {}

enum ReflectionTestEnum
{
    case A;
}

class ReflectionTestDnfArg
{
    public function __construct(
        public (ReflTestMockInterface1&ReflTestMockInterface2)|TestObject $v,
    ) {}
}

class ReflectionTest extends TestCase
{
    public function testTryClass(): void
    {
        $refl = Reflection::tryClass(TestObject::class);
        $this->assertInstanceOf(ReflectionClass::class, $refl);
        $this->assertSame(TestObject::class, $refl->getName());

        // Cached: same reflection, whatever the spelling
        $this->assertSame($refl, Reflection::tryClass(TestObject::class));
        $this->assertSame($refl, Reflection::tryClass(strtolower(TestObject::class)));
        $this->assertSame($refl, Reflection::tryClass('\\' . strtoupper(TestObject::class)));
    }

    public function testTryClassOnlyFindsClasses(): void
    {
        $this->assertNull(Reflection::tryClass('Kaly\\Tests\\NoSuchClass'));
        $this->assertNull(Reflection::tryClass(TestInterface::class));
        $this->assertNull(Reflection::tryClass(ReflectionTestTrait::class));
        $this->assertSame(ReflectionTestEnum::class, Reflection::tryClass(ReflectionTestEnum::class)?->getName());
    }

    /**
     * The answer does not depend on what the container already reflected.
     */
    public function testTryClassIgnoresCachedInterfaces(): void
    {
        // Caches the interface reflection, then refuses to build it
        try {
            (new Injector(new Container()))->make(TestInterface::class);
            $this->fail('An interface cannot be built');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('not instantiable', $e->getMessage());
        }

        $this->assertNull(Reflection::tryClass(TestInterface::class));
    }

    /**
     * A failed lookup is not cached: a class that becomes loadable later is
     * found.
     */
    public function testTryClassFindsAClassLoadedLater(): void
    {
        $class = 'KalyLateLoaded\\LateLoadedClass';
        $enabled = false;
        $loader = static function (string $name) use ($class, &$enabled): void {
            if ($enabled && $name === $class) {
                require __DIR__ . '/fixtures/LateLoadedClass.php';
            }
        };
        spl_autoload_register($loader);

        try {
            $this->assertNull(Reflection::tryClass($class));
            $enabled = true;
            $this->assertSame($class, Reflection::tryClass($class)?->getName());
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    public function testTryClassPropagatesAutoloaderErrors(): void
    {
        $loader = static function (string $name): void {
            if ($name === 'KalyBrokenAutoload\\Broken') {
                throw new RuntimeException('autoloader failed');
            }
        };
        spl_autoload_register($loader);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('autoloader failed');
            Reflection::tryClass('KalyBrokenAutoload\\Broken');
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    public function testGetParameterTypes(): void
    {
        $reflection = new ReflectionClass(ReflTestMock::class);
        $method = $reflection->getMethod('someMethod');

        // Test with union type string|int $union,
        $param = $method->getParameters()[0];
        $types = Reflection::getParameterTypes($param);
        $this->assertCount(2, $types);
        $this->assertInstanceOf(ReflectionNamedType::class, $types[0]);
        $this->assertInstanceOf(ReflectionNamedType::class, $types[1]);
        $this->assertSame('string', $types[0]->getName());
        $this->assertSame('int', $types[1]->getName());

        // Test with no type
        $param = $method->getParameters()[1];
        $types = Reflection::getParameterTypes($param);
        $this->assertCount(0, $types);

        // Test with named type
        $param = $method->getParameters()[2];
        $types = Reflection::getParameterTypes($param);
        $this->assertCount(1, $types);
        $this->assertInstanceOf(ReflectionNamedType::class, $types[0]);
        $this->assertSame('stdClass', $types[0]->getName());

        // Test with intersection type
        $param = $method->getParameters()[3];
        $types = Reflection::getParameterTypes($param);
        $this->assertCount(1, $types);
        $this->assertInstanceOf(ReflectionIntersectionType::class, $types[0]);

        // A nullable named type stays one nullable named type
        $param = $reflection->getMethod('methodWithManyParams')->getParameters()[6];
        $types = Reflection::getParameterTypes($param);
        $this->assertCount(1, $types);
        $this->assertInstanceOf(ReflectionNamedType::class, $types[0]);
        $this->assertSame('string', $types[0]->getName());
        $this->assertTrue($types[0]->allowsNull());
    }

    public function testGetParameterTypesPreservesDnfIntersections(): void
    {
        $function = new ReflectionFunction(static function ((\Countable&\Iterator)|string $value): void {});
        $types = Reflection::getParameterTypes($function->getParameters()[0]);

        $this->assertCount(2, $types);
        $this->assertInstanceOf(ReflectionIntersectionType::class, $types[0]);
        $this->assertSame('Countable&Iterator', (string) $types[0]);
        $this->assertInstanceOf(ReflectionNamedType::class, $types[1]);
        $this->assertSame('string', $types[1]->getName());
    }

    public function testGetParameterScalarType(): void
    {
        $method = (new ReflectionClass(ReflTestMock::class))->getMethod('methodWithManyParams');
        $params = $method->getParameters();

        $string = Reflection::getParameterScalarType($params[0]);
        $this->assertInstanceOf(ReflectionNamedType::class, $string);
        $this->assertSame('string', $string->getName());
        $this->assertFalse($string->allowsNull());

        $int = Reflection::getParameterScalarType($params[1]);
        $this->assertInstanceOf(ReflectionNamedType::class, $int);
        $this->assertSame('int', $int->getName());

        $bool = Reflection::getParameterScalarType($params[2]);
        $this->assertInstanceOf(ReflectionNamedType::class, $bool);
        $this->assertSame('bool', $bool->getName());

        $nullableString = Reflection::getParameterScalarType($params[6]);
        $this->assertInstanceOf(ReflectionNamedType::class, $nullableString);
        $this->assertSame('string', $nullableString->getName());
        $this->assertTrue($nullableString->allowsNull());

        $nullable = new ReflectionFunction(static function (?int $int, ?float $float, ?bool $bool): void {});
        foreach ($nullable->getParameters() as $index => $param) {
            $type = Reflection::getParameterScalarType($param);
            $this->assertInstanceOf(ReflectionNamedType::class, $type);
            $this->assertSame(['int', 'float', 'bool'][$index], $type->getName());
            $this->assertTrue($type->allowsNull());
        }
    }

    public function testGetParameterScalarTypeRejectsNonScalarTypes(): void
    {
        $method = (new ReflectionClass(ReflTestMock::class))->getMethod('someMethod');
        $params = $method->getParameters();

        // string|int union, untyped, class and intersection types
        foreach ([0, 1, 2, 3] as $index) {
            $this->assertNull(Reflection::getParameterScalarType($params[$index]));
        }

        $builtins = (new ReflectionClass(ReflTestMock::class))
            ->getMethod('methodWithBuiltinTypes')
            ->getParameters();
        // mixed, iterable, callable, object, array, false, true and null
        foreach ([0, 1, 2, 3, 8, 9, 10, 11] as $index) {
            $this->assertNull(Reflection::getParameterScalarType($builtins[$index]));
        }
    }

    public function testGetClassName(): void
    {
        $this->assertSame(stdClass::class, Reflection::getClassName(stdClass::class));
        $this->assertSame(stdClass::class, Reflection::getClassName(new stdClass()));
        $this->assertSame(ReflTestMock::class, Reflection::getClassName(new ReflTestMock()));
    }

    public function testGetShortClassName(): void
    {
        $this->assertSame('stdClass', Reflection::getShortClassName(stdClass::class));
        $this->assertSame('stdClass', Reflection::getShortClassName(new stdClass()));
        $this->assertSame('ReflTestMock', Reflection::getShortClassName(ReflTestMock::class));
        $this->assertSame('ReflTestMock', Reflection::getShortClassName(new ReflTestMock()));
        $this->assertSame('Container', Reflection::getShortClassName('Kaly\\Di\\Container'));
    }

    public function testGetClassNamespace(): void
    {
        $this->assertSame('', Reflection::getClassNamespace(stdClass::class));
        $this->assertSame('', Reflection::getClassNamespace(new stdClass()));
        $this->assertSame('Kaly\\Tests\\Mocks', Reflection::getClassNamespace(ReflTestMock::class));
        $this->assertSame('Kaly\\Tests\\Mocks', Reflection::getClassNamespace(new ReflTestMock()));
        $this->assertSame('Kaly\\Di', Reflection::getClassNamespace('Kaly\\Di\\Container'));
    }

    public function testGetParameterClass(): void
    {
        $method = (new ReflectionClass(ReflTestMock::class))->getMethod('someMethod');
        $params = $method->getParameters();

        // string|int union: no class
        $this->assertNull(Reflection::getParameterClass($params[0]));
        // untyped: no class
        $this->assertNull(Reflection::getParameterClass($params[1]));
        // stdClass: class found
        $class = Reflection::getParameterClass($params[2]);
        $this->assertInstanceOf(ReflectionClass::class, $class);
        $this->assertSame(stdClass::class, $class->getName());
        // intersection: no single class
        $this->assertNull(Reflection::getParameterClass($params[3]));
        // ?stdClass nullable: class found
        $nullable = Reflection::getParameterClass($params[4]);
        $this->assertInstanceOf(ReflectionClass::class, $nullable);
        $this->assertSame(stdClass::class, $nullable->getName());
        // int builtin: no class
        $this->assertNull(Reflection::getParameterClass($params[5]));
    }

    public function testGetParameterClassUnionWithClass(): void
    {
        $constructor = (new ReflectionClass(TestUnionClass::class))->getConstructor();
        $this->assertNotNull($constructor);
        $params = $constructor->getParameters();

        $class = Reflection::getParameterClass($params[0]);
        $this->assertInstanceOf(ReflectionClass::class, $class);
        $this->assertSame(TestObject::class, $class->getName());
    }

    public function testGetParameterClassBuiltin(): void
    {
        $method = (new ReflectionClass(ReflTestMock::class))->getMethod('methodWithBuiltinTypes');
        $params = $method->getParameters();

        // mixed, iterable, callable, object, bool, int, float, string, array, false, true, null
        foreach ($params as $param) {
            $this->assertNull(Reflection::getParameterClass($param));
        }
    }

    public function testGetParameterClassNames(): void
    {
        $method = (new ReflectionClass(ReflTestMock::class))->getMethod('someMethod');
        $params = $method->getParameters();

        // string|int union: no class name
        $this->assertNull(Reflection::getParameterClassName($params[0]));
        // untyped: no class name
        $this->assertNull(Reflection::getParameterClassName($params[1]));
        // stdClass
        $this->assertSame(stdClass::class, Reflection::getParameterClassName($params[2]));
        // intersection: no single name
        $this->assertNull(Reflection::getParameterClassName($params[3]));
        // ?stdClass nullable
        $this->assertSame(stdClass::class, Reflection::getParameterClassName($params[4]));
        // int builtin
        $this->assertNull(Reflection::getParameterClassName($params[5]));

        // union with one object member: that unique object type wins
        $constructor = (new ReflectionClass(TestUnionClass::class))->getConstructor();
        $this->assertNotNull($constructor);
        $this->assertSame(TestObject::class, Reflection::getParameterClassName($constructor->getParameters()[0]));

        $ambiguous = (new ReflectionClass(TestAmbiguousArg::class))->getConstructor()?->getParameters()[0];
        $this->assertNotNull($ambiguous);
        $this->assertSame(
            [TestObject::class, \Kaly\Tests\Mocks\TestObjectB::class],
            Reflection::getParameterClassNames($ambiguous),
        );
        $this->assertNull(Reflection::getParameterClassName($ambiguous));

        // A DNF branch that is an intersection makes the object type ambiguous:
        // the other named branch is not the unique object type of the parameter.
        $dnf = (new ReflectionClass(ReflectionTestDnfArg::class))->getConstructor()?->getParameters()[0];
        $this->assertNotNull($dnf);
        $this->assertSame([TestObject::class], Reflection::getParameterClassNames($dnf));
        $this->assertNull(Reflection::getParameterClassName($dnf));
        $this->assertNull(Reflection::getParameterClass($dnf));
    }
}

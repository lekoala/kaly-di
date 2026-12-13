<?php

declare(strict_types=1);

namespace Kaly\Di;

use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

/**
 * Reflection helpers without container dependency.
 *
 * Unlike Parameters (internal resolution engine), these methods never read
 * definitions, never throw container exceptions and are safe to use anywhere.
 *
 * tryClass() shares the process-duration cache used by the container
 * ({@see ReflectionCache}, internal); the other helpers are stateless.
 *
 * @api
 */
final class Reflection
{
    /**
     * The reflection of an existing class, or null when it does not exist.
     *
     * Interfaces and traits are not classes and return null; enums are
     * classes. Successful lookups are cached for the duration of the process,
     * once per class whatever the spelling of `$class` (class names are
     * case-insensitive), so names from user input cannot grow the cache.
     * Failed lookups are never cached: a class loaded later is found.
     * Exceptions thrown by an autoloader propagate: null means "no such
     * class", not "loading failed".
     *
     * @return ReflectionClass<object>|null
     */
    public static function tryClass(string $class): ?ReflectionClass
    {
        return ReflectionCache::tryReflection($class);
    }

    /**
     * The named or intersection types declared by a parameter.
     *
     * A union contributes each of its member types; a single named or
     * intersection type contributes itself. An untyped parameter has no types.
     * DNF union members that are intersections are preserved as intersections.
     *
     * @return list<ReflectionNamedType|ReflectionIntersectionType>
     */
    public static function getParameterTypes(ReflectionParameter $param): array
    {
        $reflectionType = $param->getType();

        if (!$reflectionType) {
            return [];
        }

        if ($reflectionType instanceof ReflectionUnionType) {
            return array_values($reflectionType->getTypes());
        }

        if ($reflectionType instanceof ReflectionNamedType || $reflectionType instanceof ReflectionIntersectionType) {
            return [$reflectionType];
        }

        return [];
    }

    /**
     * The scalar type declared by a parameter, or null for any other type.
     *
     * Only the four classic scalar types (`string`, `int`, `float` and
     * `bool`) are recognized, including their nullable forms. Complex unions,
     * intersections, literal boolean types (`true` and `false`) and non-scalar
     * types are rejected. Nullability is read from the returned type with
     * {@see ReflectionNamedType::allowsNull()}.
     */
    public static function getParameterScalarType(ReflectionParameter $param): ?ReflectionNamedType
    {
        $type = $param->getType();

        if (!$type instanceof ReflectionNamedType) {
            return null;
        }

        return $type->isBuiltin() && in_array($type->getName(), ['string', 'int', 'float', 'bool'], true)
            ? $type
            : null;
    }

    /**
     * Every non-builtin named type of a parameter, without instantiating
     * a ReflectionClass.
     *
     * A union contributes each object candidate. An intersection has no single
     * class name and contributes nothing. `self` and `parent` are resolved
     * against the declaring class.
     *
     * @return list<class-string>
     */
    public static function getParameterClassNames(ReflectionParameter $param): array
    {
        $names = [];
        foreach (self::getParameterTypes($param) as $type) {
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $names[] = TypeMatcher::className($type, $param->getDeclaringClass());
            }
        }
        return $names;
    }

    /**
     * The unique object type of a parameter, or null when absent or ambiguous.
     *
     * Unlike reading the first member of a union, this method never hides an
     * ambiguity: `Foo|Bar` returns null and the caller must choose explicitly.
     * A union containing an intersection branch (a DNF type) is ambiguous too,
     * even when its only named object branch is unambiguous on its own.
     *
     * @return class-string|null
     */
    public static function getParameterClassName(ReflectionParameter $param): ?string
    {
        $hasIntersection = false;
        foreach (self::getParameterTypes($param) as $type) {
            if ($type instanceof ReflectionIntersectionType) {
                $hasIntersection = true;
                break;
            }
        }
        $names = self::getParameterClassNames($param);
        return count($names) === 1 && !$hasIntersection ? $names[0] : null;
    }

    /**
     * Resolve the class of a parameter, skipping builtin types.
     *
     * On a union, null is returned unless exactly one object type is declared.
     * An intersection has no single class, so null is returned.
     *
     * See https://php.watch/versions/8.0/deprecated-reflectionparameter-methods#getClass.
     *
     * @return ReflectionClass<object>|null
     */
    public static function getParameterClass(ReflectionParameter $param): ?ReflectionClass
    {
        $name = self::getParameterClassName($param);
        return $name === null ? null : new ReflectionClass($name);
    }

    /**
     * Get a class name from a string or object.
     */
    public static function getClassName(string|object $class): string
    {
        if (is_object($class)) {
            $class = $class::class;
        }
        return $class;
    }

    /**
     * Get a class name without namespace.
     */
    public static function getShortClassName(string|object $class): string
    {
        $class = self::getClassName($class);
        $pos = strrpos($class, '\\');
        return $pos === false ? $class : substr($class, $pos + 1);
    }

    /**
     * Get a class namespace.
     *
     * @param class-string|object $class
     */
    public static function getClassNamespace(string|object $class): string
    {
        $class = self::getClassName($class);
        $pos = strrpos($class, '\\');
        return $pos === false ? '' : substr($class, 0, $pos);
    }
}

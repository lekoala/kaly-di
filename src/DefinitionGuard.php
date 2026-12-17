<?php

declare(strict_types=1);

namespace Kaly\Di;

use Closure;

/**
 * Shared configuration invariants, diagnostics and parameter-lookup helpers
 * used by both Definitions and Container.
 *
 * @internal
 */
final class DefinitionGuard
{
    /**
     * Never auto-wire the container internals (the container, matched with
     * is_a() so a class_alias() spelling of its final name is covered too,
     * or Definitions) nor internal PHP classes, which are values or
     * resources rather than services.
     *
     * @param class-string $class
     */
    public static function isAutowirable(string $class): bool
    {
        if (is_a($class, Container::class, true) || $class === Definitions::class) {
            return false;
        }
        $reflection = ReflectionCache::tryReflection($class);
        return $reflection !== null && $reflection->isInstantiable() && !$reflection->isInternal();
    }

    /** @param array<string,list<string>> $groups */
    public static function assertNoMergeConflicts(array $groups): void
    {
        $sections = [];
        foreach ($groups as $title => $conflicts) {
            if ($conflicts !== []) {
                sort($conflicts);
                $sections[] = "{$title}:\n- " . implode("\n- ", $conflicts);
            }
        }
        if ($sections !== []) {
            throw new DefinitionException(
                "Cannot merge definitions because conflicts were found (use rebind() or remove() for intentional replacements):\n"
                    . implode("\n", $sections),
            );
        }
    }

    /**
     * A given id can only be owned once, whether by a value or by an alias.
     *
     * @param array<string,class-string|object> $values
     * @param array<string,string> $aliases
     */
    public static function assertNotDefined(array $values, array $aliases, string $id): void
    {
        if (array_key_exists($id, $values) || array_key_exists($id, $aliases)) {
            throw new DefinitionException(
                "Service `{$id}` is already defined (use rebind() for an intentional replacement)",
            );
        }
    }

    /**
     * Human-readable owner of configured parameters for an error message, e.g.
     * `Foo` or `Foo (id `bar`, target `FooAlias`)`: the class as declared,
     * plus every other spelling the parameter lookup covered, so an error
     * never points at an id the configuration does not mention.
     */
    public static function describeParameterOwner(string $class, string $id, ?string $target = null): string
    {
        $target = $target !== null ? self::normalizeId($target) : null;
        if ($target === $class || $target === $id) {
            $target = null;
        }
        $parts = [];
        if ($id !== $class) {
            $parts[] = "id `{$id}`";
        }
        if ($target !== null) {
            $parts[] = "target `{$target}`";
        }
        return $parts === [] ? "`{$class}`" : "`{$class}` (" . implode(', ', $parts) . ')';
    }

    /**
     * Merge configured parameters across every spelling the lookup covers.
     *
     * Keys are ordered least to most specific: the class as declared, the
     * binding target as written (a class_alias() or case variant of the class
     * keeps its own configuration), then the service id. A repeated key is
     * kept at its most specific position, so the service id always wins. When
     * nothing is configured at all, the key handling is skipped entirely: the
     * hot resolution path stays free of it.
     *
     * @param array<string,array<string,mixed>> $parameters
     * @return array<string,mixed>
     */
    public static function mergeConfiguredParameters(
        array $parameters,
        string $class,
        string $id,
        ?string $target = null,
    ): array {
        if ($parameters === []) {
            return [];
        }

        $id = self::normalizeId($id);
        $target = $target !== null ? self::normalizeId($target) : null;

        if (
            !array_key_exists($class, $parameters)
            && !array_key_exists($id, $parameters)
            && ($target === null || !array_key_exists($target, $parameters))
        ) {
            return [];
        }

        $keys = [];
        if ($class !== $target && $class !== $id) {
            $keys[] = $class;
        }
        if ($target !== null && $target !== $id) {
            $keys[] = $target;
        }
        $keys[] = $id;

        $configured = [];
        foreach ($keys as $key) {
            $configured = array_replace($configured, $parameters[$key] ?? []);
        }
        return $configured;
    }

    /**
     * @param array<string,string> $aliases
     */
    public static function assertNotAlias(array $aliases, string $id): void
    {
        if (array_key_exists($id, $aliases)) {
            throw new DefinitionException("`{$id}` is an alias: configure its target instead of the alias itself.");
        }
    }

    /**
     * The original exception type and message, for a wrapper message.
     *
     * When the caught exception is itself a wrapper, only the root cause is
     * named: embedding the whole nested message instead would repeat it at
     * every level of nesting. The full chain stays available through
     * getPrevious().
     */
    public static function exceptionDescription(\Throwable $e): string
    {
        $description = 'threw exception: `' . $e::class . '`';
        $root = self::rootCause($e);
        if ($root->getMessage() === '') {
            return $description;
        }
        if ($root === $e) {
            return $description . ': ' . $root->getMessage();
        }
        return $description . ' (caused by `' . $root::class . '`: ' . $root->getMessage() . ')';
    }

    /**
     * The deepest exception in a getPrevious() chain: $e itself when it has
     * no previous.
     */
    public static function rootCause(\Throwable $e): \Throwable
    {
        $root = $e;
        while ($root->getPrevious() !== null) {
            $root = $root->getPrevious();
        }
        return $root;
    }

    /**
     * Drop a leading backslash, as PHP does for a class name reference. Every
     * id is stored and looked up in this form. Never autoloads.
     */
    public static function normalizeId(string $id): string
    {
        return ltrim($id, '\\');
    }

    /**
     * Development assertion helper: a namespaced id naming a class or an
     * interface must be written as declared (use `Foo::class`), otherwise it
     * would not match the class hierarchy at resolution. A short id such as
     * `closure` stays a free custom id. Only called from assert(): it may
     * autoload.
     */
    public static function isCanonicalId(string $id): bool
    {
        if (!str_contains($id, '\\')) {
            return true;
        }
        $class = ReflectionCache::canonicalName($id);
        return $class === null || $class === $id;
    }

    /**
     * Development assertion helper: is a value compatible with a class id (a
     * class or an interface)? Custom ids accept anything. Only called from
     * assert().
     *
     * @param class-string|object $value
     */
    public static function isCompatibleReplacement(string $id, string|object $value): bool
    {
        if ($value === $id || !self::isClassId($id)) {
            return true;
        }
        return is_string($value) ? is_a($value, $id, true) : $value instanceof $id;
    }

    /**
     * Diagnostic for a failed isCompatibleReplacement() assertion.
     *
     * @param class-string|object $value
     */
    public static function replacementMismatch(string $id, string|object $value): string
    {
        if (is_string($value)) {
            return "Class `{$value}` does not implement `{$id}`";
        }
        if ($value instanceof Closure) {
            return "Closure does not implement `{$id}`";
        }
        $valueClass = $value::class;
        return "Object `{$valueClass}` does not implement `{$id}`";
    }

    /**
     * An entry registered under a class or an interface must produce an
     * instance of it, whatever its form. Custom ids may produce any object.
     *
     * Only reached for a mismatch, once per resolved service: autoloading the
     * id here only visits a service the runtime actually uses.
     *
     * @throws DefinitionException
     */
    public static function assertMatchesClassId(object $instance, string $id): void
    {
        if ($instance instanceof $id) {
            return;
        }
        if (ReflectionCache::canonicalName($id) === $id) {
            $type = $instance::class;
            throw new DefinitionException(
                "The definition for `{$id}` produced `{$type}`, which does not implement `{$id}`.",
            );
        }
    }

    /**
     * Human-readable description of a definition value for error messages.
     *
     * Objects and closures include their instance id so that two distinct
     * instances of the same class are not rendered identically.
     *
     * @param class-string|object $value
     */
    public static function describeValue(string|object $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if ($value instanceof Closure) {
            return 'Closure#' . spl_object_id($value);
        }
        return $value::class . '#' . spl_object_id($value);
    }

    /**
     * Whether an id is the declared name of a class or an interface. A short
     * custom id such as `closure` is not the `Closure` class id.
     *
     * May autoload, so it is only ever reached from within assert().
     */
    public static function isClassId(string $id): bool
    {
        return ReflectionCache::canonicalName($id) === $id;
    }
}

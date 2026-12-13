<?php

declare(strict_types=1);

namespace Kaly\Di;

use Closure;
use Psr\Container\ContainerInterface;

/**
 * Fluent builder for container configuration.
 *
 * Each registration method expresses one intention:
 *
 * - bind() chooses the class constructed for a service id,
 * - instance() provides an existing object,
 * - factory() provides a construction function,
 * - alias() shares the identity of another service.
 *
 * Values configured with parameters() are literal values. In particular, a
 * closure is passed as a closure. deferred() marks the closure arguments that
 * must be evaluated against the container at resolution time.
 *
 * Invalid configuration is reported in two ways, based on its cost:
 *
 * - Unconditional configuration invariants (duplicate ids, merge collisions,
 *   invalid rebind/remove operations, illegal factory results) always throw a
 *   DefinitionException. They are already known and cheap to check, and must
 *   behave identically whether or not assertions are enabled.
 * - Checks that may autoload or reflect code the runtime might never use (class
 *   existence, binding compatibility) use assert(). They give immediate
 *   development feedback without forcing production to visit unused services.
 *
 * The real validation of a composition is its test suite: building each real
 * configuration and resolving its real entry points exercises every visited
 * path. Kaly deliberately does not audit the whole graph ahead of time.
 *
 * Read API: has(), serviceIds(), definitionFor(), aliasFor(), parametersFor()
 * and callbacksFor(). The runtime helpers used by the Container (allParametersFor(),
 * callbacksForClass(), conventionCandidates())
 * and expand() are internal plumbing; they are not part of the supported
 * public API.
 *
 * Merge validation intentionally aggregates every conflict before mutating
 * any state. Keeping that single atomic contract in the owning class is
 * simpler than extracting a parallel representation of the same state purely
 * to satisfy a size metric.
 *
 * @mago-expect lint:kan-defect
 */
final class Definitions
{
    /**
     * Store definitions as a map.
     * Typically, the key is a class name or a custom id.
     * Class strings are resolved to a class instance while objects are returned as is.
     * Factory definitions are wrapped so a closure can itself be an instance.
     *
     * @var array<string,class-string|object>
     */
    private array $values = [];

    /**
     * Alias map: alias id => target id.
     *
     * An alias delegates resolution to its target: get(alias) returns
     * get(target), configured once. Aliases cannot carry parameters or
     * callbacks of their own.
     *
     * @var array<string,string>
     */
    private array $aliases = [];

    /**
     * Defines callbacks to be called after an object is instantiated
     *
     * @var array<string,array<string|int,Closure>>
     */
    private array $callbacks = [];

    /**
     * Defines parameters passed to a given id
     *
     * @var array<string,array<string,mixed>>
     */
    private array $parameters = [];

    /**
     * Naming conventions, in registration order.
     *
     * Conventions never create explicit definitions: they are resolved on
     * demand for interfaces with no explicit value or alias.
     *
     * @var list<ConventionRule>
     */
    private array $conventions = [];

    /**
     * Create an empty definitions builder.
     *
     * Use the explicit registration methods instead of heterogeneous maps:
     * bind(), instance(), factory() and alias() each have one meaning.
     */
    public function __construct()
    {
        if (func_num_args() > 0) {
            throw new DefinitionException(
                'Definition arrays are no longer supported: use bind(), instance(), factory() and alias() to register entries explicitly.',
            );
        }
    }

    /**
     * Pre PHP 8.4 helper for a better syntax.
     */
    public static function create(): self
    {
        if (func_num_args() > 0) {
            throw new DefinitionException(
                'Definition arrays are no longer supported: use bind(), instance(), factory() and alias() to register entries explicitly.',
            );
        }
        return new self();
    }

    /**
     * Merge another Definitions object into this one.
     *
     * Merging is additive, atomic and strict: service definitions, aliases,
     * identically named parameters, identically named callbacks and duplicate
     * convention sources are conflicts, even when both sides declare the exact
     * same value, because two modules would own the same decision. Conflicts
     * are reported before anything is mutated, so a failed merge leaves this
     * object completely unchanged.
     *
     * Use rebind(), or remove() followed by a fresh registration, after a merge
     * for an intentional replacement.
     */
    public function merge(Definitions $definitions): self
    {
        $currentIds = $this->values + $this->aliases;
        $incomingIds = $definitions->values + $definitions->aliases;
        $collisions = array_map(
            static fn(int|string $id): string => (string) $id,
            array_keys(array_intersect_key($incomingIds, $currentIds)),
        );
        $parameterConflicts = array_map(
            static fn(array $conflict): string => "{$conflict[0]}::\${$conflict[1]}",
            self::nestedKeyConflicts($this->parameters, $definitions->parameters),
        );
        $callbackConflicts = array_map(
            static fn(array $conflict): string => "{$conflict[0]}::{$conflict[1]}",
            self::nestedKeyConflicts($this->callbacks, $definitions->callbacks),
        );

        $currentFroms = array_map(static fn(ConventionRule $rule): string => $rule->from, $this->conventions);
        $duplicateFroms = [];
        foreach ($definitions->conventions as $rule) {
            if (in_array($rule->from, $currentFroms, true)) {
                $duplicateFroms[] = $rule->describe();
            }
        }

        if ($collisions !== [] || $parameterConflicts !== [] || $callbackConflicts !== [] || $duplicateFroms !== []) {
            $sections = [];
            foreach ([
                'Service ids already defined' => $collisions,
                'Parameters already defined' => $parameterConflicts,
                'Callbacks already defined' => $callbackConflicts,
                'Conventions already defined' => $duplicateFroms,
            ] as $title => $conflicts) {
                if ($conflicts !== []) {
                    sort($conflicts);
                    $sections[] = "{$title}:\n- " . implode("\n- ", $conflicts);
                }
            }
            throw new DefinitionException(
                "Cannot merge definitions because conflicts were found (use rebind() or remove() for intentional replacements):\n"
                    . implode("\n", $sections),
            );
        }

        // Build the whole result first: AliasValidator can still reject the
        // combined graph, and a failed merge must leave this object untouched.
        $values = $this->values + $definitions->values;
        $aliases = $this->aliases + $definitions->aliases;
        $conventions = [...$this->conventions, ...$definitions->conventions];

        $callbacks = $this->callbacks;
        foreach ($definitions->callbacks as $key => $entries) {
            $callbacks[$key] = ($callbacks[$key] ?? []) + $entries;
        }

        $parameters = $this->parameters;
        foreach ($definitions->parameters as $key => $entries) {
            $parameters[$key] = ($parameters[$key] ?? []) + $entries;
        }

        AliasValidator::assertValid($aliases, $parameters, $callbacks);

        $this->values = $values;
        $this->aliases = $aliases;
        $this->conventions = $conventions;
        $this->callbacks = $callbacks;
        $this->parameters = $parameters;

        return $this;
    }

    /**
     * Create a container owning a snapshot of these definitions.
     *
     * The builder remains mutable: it can be adjusted and used to create other
     * containers. Configuration arrays are isolated by PHP's copy-on-write
     * semantics. Objects registered with instance(), and objects captured by
     * factories or deferred parameters, are not cloned.
     */
    public function createContainer(): Container
    {
        return new Container($this);
    }

    /**
     * Check if an id has an explicit definition or is an alias.
     */
    public function has(string $id): bool
    {
        $id = DefinitionGuard::normalizeId($id);
        return array_key_exists($id, $this->values) || array_key_exists($id, $this->aliases);
    }

    /**
     * Every explicitly defined service id, including aliases.
     *
     * Configuration-only entries (parameters or callbacks without a service
     * definition) are not service ids. The order is not part of the contract.
     *
     * @return list<string>
     */
    public function serviceIds(): array
    {
        return array_map(static fn(int|string $id): string => (string) $id, [
            ...array_keys($this->values),
            ...array_keys($this->aliases),
        ]);
    }

    /**
     * The explicit definition registered for an id, or null.
     *
     * A factory is returned as its original closure; the internal wrapper only
     * exists to distinguish factories from closure instances.
     *
     * @return class-string|object|null
     */
    public function definitionFor(string $id): string|object|null
    {
        $id = DefinitionGuard::normalizeId($id);
        $value = $this->values[$id] ?? null;
        return $value instanceof FactoryDefinition ? $value->factory : $value;
    }

    /**
     * Target of an alias, or null when the id is not an alias.
     */
    public function aliasFor(string $id): ?string
    {
        $id = DefinitionGuard::normalizeId($id);
        return $this->aliases[$id] ?? null;
    }

    /**
     * Similar to definitionFor(), but expand a factory using the container.
     *
     * A factory must return the service object. Returning a class-string is
     * rejected: class construction is expressed with bind(), not hidden inside
     * a second implicit resolution phase.
     *
     * @internal Runtime helper used by Container::build().
     * @return class-string|object|null
     */
    public function expand(string $id, ContainerInterface $container): string|object|null
    {
        $id = DefinitionGuard::normalizeId($id);
        $entry = $this->values[$id] ?? null;
        if ($entry instanceof FactoryDefinition) {
            $entry = ($entry->factory)($container);
            if (!is_object($entry)) {
                throw new DefinitionException(
                    "The factory registered for `{$id}` must return an object, got " . get_debug_type($entry) . '.',
                );
            }
        }
        return $entry;
    }

    /**
     * Provide an existing object as a service.
     *
     * The object is shared as-is by every container created from these
     * definitions. A closure is a valid object value: use this method when the
     * closure itself is the service.
     */
    public function instance(string $id, object $instance): self
    {
        $id = self::writableId($id);
        DefinitionGuard::assertNotDefined($this->values, $this->aliases, $id);
        assert(
            DefinitionGuard::isCompatibleReplacement($id, $instance),
            DefinitionGuard::replacementMismatch($id, $instance),
        );
        $this->values[$id] = $instance;
        return $this;
    }

    /**
     * Register a factory for a service.
     *
     * The closure is called with the container as its only argument and must
     * return the service object. Factory parameters are not autowired: declare
     * the parameter as the container (`ContainerInterface`, or the concrete
     * `Container` — the actual argument, whose `get()` is generic-typed) and
     * fetch other services with `$c->get(...)`.
     *
     * @param Closure(Container): object $factory
     */
    public function factory(string $id, Closure $factory): self
    {
        $id = self::writableId($id);
        DefinitionGuard::assertNotDefined($this->values, $this->aliases, $id);
        $this->values[$id] = new FactoryDefinition($factory);
        return $this;
    }

    /**
     * Bind a service id to the class constructed for it.
     *
     * The id is usually an interface or abstract class, but a custom id can
     * also describe a construction. `$concrete` is built as a separate
     * instance: a factory defined for `$concrete` is ignored. Use alias() to share the same instance.
     *
     * @param class-string $concrete
     * @param array<string,mixed> $parameters Constructor arguments configured for $abstract
     */
    public function bind(string $abstract, string $concrete, array $parameters = []): self
    {
        $abstract = self::writableId($abstract);
        DefinitionGuard::assertNotDefined($this->values, $this->aliases, $abstract);
        assert(class_exists($concrete), "Class `{$concrete}` does not exist");
        assert(
            !DefinitionGuard::isClassId($abstract) || is_a($concrete, $abstract, true),
            "Class `{$concrete}` does not implement `{$abstract}`",
        );
        $this->values[$abstract] = $concrete;
        foreach ($parameters as $name => $value) {
            $this->parameter($abstract, (string) $name, $value);
        }
        return $this;
    }

    /**
     * Declare a naming convention for interfaces, resolved on demand.
     *
     * Only the `{module}` (one or more namespace segments) and `{name}` (a
     * single segment) placeholders are allowed. `{name}` is mandatory in the
     * source template, each variable is captured at most once, and the target
     * may only reuse captured variables:
     *
     * ```php
     * $definitions->bindConvention(
     *     'App\\{module}\\Domain\\{name}',
     *     'App\\{module}\\Infrastructure\\Doctrine{name}',
     * );
     * ```
     *
     * A convention never creates an explicit definition: an explicit `bind()`
     * (or `instance()`/`factory()`/`alias()`) for the same interface wins
     * naturally. Overlapping conventions are allowed at registration; when
     * several match the same requested interface, resolution fails instead of
     * picking one. Only existing interfaces are eligible, and only at
     * resolution time.
     *
     * Lifecycle matches bind(): the interface id and the concrete class id are
     * distinct shared instances. Use explicit alias() entries when several ids
     * must share one service identity.
     */
    public function bindConvention(string $from, string $to): self
    {
        $rule = ConventionRule::parse($from, $to);
        foreach ($this->conventions as $existing) {
            if ($existing->from === $rule->from) {
                throw new DefinitionException(
                    "Convention `{$rule->from}` is already defined. Overlapping conventions are allowed, but the same source template cannot be declared twice.",
                );
            }
        }
        $this->conventions[] = $rule;
        return $this;
    }

    /**
     * Candidate implementations for a canonical id, in registration order.
     *
     * Pure string transformation: never autoloads, never reflects, never
     * caches misses. The caller decides when an id is eligible (only existing
     * interfaces) and how to report zero, one or several matches.
     *
     * @param class-string $id
     * @return list<array{candidate:string,from:string,to:string}>
     *
     * @internal
     */
    public function conventionCandidates(string $id): array
    {
        $id = DefinitionGuard::normalizeId($id);
        $matches = [];
        foreach ($this->conventions as $rule) {
            $candidate = $rule->candidateFor($id);
            if ($candidate !== null) {
                $matches[] = [
                    'candidate' => $candidate,
                    'from' => $rule->from,
                    'to' => $rule->to,
                ];
            }
        }
        return $matches;
    }

    /**
     * Make an id an alias of another service.
     *
     * get(alias) returns get(target): the same shared instance, configured
     * once. The target may be an explicit definition, another alias, a
     * convention-backed service, or a concrete autowirable class. Its
     * availability is validated when it is resolved, which also allows
     * forward references in a composition.
     *
     * Aliases cannot carry their own parameters or callbacks, and alias cycles
     * are rejected.
     */
    public function alias(string $alias, string $target): self
    {
        $alias = self::writableId($alias);
        $target = self::writableId($target);
        DefinitionGuard::assertNotDefined($this->values, $this->aliases, $alias);
        AliasValidator::assertHasNoOwnConfiguration($alias, $this->parameters, $this->callbacks);
        if (AliasValidator::wouldCycle($this->aliases, $alias, $target)) {
            throw new DefinitionException("Cannot alias `{$alias}` to `{$target}`: that would create an alias cycle.");
        }

        $this->aliases[$alias] = $target;
        return $this;
    }

    /**
     * Intentionally replace an existing definition.
     *
     * A class-string defines a new independent construction, like bind(). An
     * object is used as the replacement instance, like instance(); a closure is
     * therefore the service object itself, not a factory. Use remove() followed
     * by factory() to replace a definition with a factory.
     *
     * Constructor parameters and callbacks are intentionally preserved: a
     * replacement changes the implementation, not the configuration owned by
     * the id.
     *
     * @param class-string|object $implementation
     */
    public function rebind(string $id, string|object $implementation): self
    {
        if (func_num_args() > 2) {
            throw new DefinitionException(
                'rebind() no longer accepts expected or resetConfiguration arguments: express preconditions in PHP and use remove() before a clean re-registration.',
            );
        }
        $id = self::writableId($id);
        if (!array_key_exists($id, $this->values)) {
            throw new DefinitionException(
                "Cannot rebind `{$id}`: no existing definition was found. Define it first with bind(), instance() or factory().",
            );
        }
        if (is_string($implementation)) {
            assert(class_exists($implementation), "Class `{$implementation}` does not exist");
        }
        assert(
            DefinitionGuard::isCompatibleReplacement($id, $implementation),
            DefinitionGuard::replacementMismatch($id, $implementation),
        );

        $this->values[$id] = $implementation;
        return $this;
    }

    /**
     * Remove a service definition or alias, together with the parameters and
     * callbacks owned by that exact id.
     *
     * Removal is explicit: removing an unknown id is an error. Combined with
     * a fresh registration, it covers replacements that rebind() does not
     * express, such as replacing a service with a factory.
     */
    public function remove(string $id): self
    {
        $id = self::writableId($id);
        $exists =
            array_key_exists($id, $this->values)
            || array_key_exists($id, $this->aliases)
            || array_key_exists($id, $this->parameters)
            || array_key_exists($id, $this->callbacks);
        if (!$exists) {
            throw new DefinitionException("Cannot remove `{$id}`: no definition, alias or configuration was found.");
        }

        unset($this->values[$id], $this->aliases[$id], $this->parameters[$id], $this->callbacks[$id]);
        return $this;
    }

    /**
     * Provide a parameter for an entry.
     *
     * Values are literal: a closure is passed as a closure. Use deferred() when
     * a value must be computed against the container at resolution time.
     */
    public function parameter(string $id, string $name, mixed $value): self
    {
        $id = self::writableId($id);
        DefinitionGuard::assertNotAlias($this->aliases, $id);
        $this->parameters[$id][$name] = $value;
        return $this;
    }

    /**
     * Provide a list of parameters for an entry.
     *
     * Used with named parameters, eg:
     * `parameters(Xyz::class, param1: 'somevalue', param2: 'someotherval')`.
     */
    public function parameters(string $__id, mixed ...$params): self
    {
        foreach (self::namedParameters($params) as $name => $value) {
            $this->parameter($__id, $name, $value);
        }
        return $this;
    }

    /**
     * Provide parameters computed against the container at resolution time.
     *
     * Each closure receives the container as its only argument and its result
     * is used as-is. The computation is not autowired and has no cache of its
     * own. Use parameters() for literal values; in particular, a closure
     * configured there remains the closure itself.
     *
     * @param Closure(ContainerInterface): mixed ...$params
     */
    public function deferred(string $__id, Closure ...$params): self
    {
        foreach (self::namedParameters($params) as $name => $factory) {
            $this->parameter($__id, $name, new Deferred($factory));
        }
        return $this;
    }

    /**
     * Complete missing parameters for an entry.
     *
     * Existing keys are never replaced, including keys explicitly set to null.
     * Uses the same named-argument ergonomics as parameters().
     */
    public function defaults(string $__id, mixed ...$params): self
    {
        $id = self::writableId($__id);
        DefinitionGuard::assertNotAlias($this->aliases, $id);
        $this->parameters[$id] = ($this->parameters[$id] ?? []) + self::namedParameters($params);
        return $this;
    }

    /**
     * Register constructor parameters read from environment variables.
     *
     * The convention is explicit: `$prefix` is required, and each parameter
     * name becomes UPPER_SNAKE_CASE. Only variables present in the source are
     * registered, so constructor defaults and autowiring keep applying to
     * everything else. The whole mapping runs before anything is written: an
     * invalid variable leaves this collection untouched.
     *
     * @param class-string $class Concrete class whose constructor receives the values
     * @param array<string, string|null>|null $env Explicit source; null reads the process environment
     * @throws DefinitionException
     */
    public function parametersFromEnv(string $class, string $prefix, #[\SensitiveParameter] ?array $env = null): self
    {
        DefinitionGuard::assertNotAlias($this->aliases, self::writableId($class));
        foreach (EnvParameters::map($class, $prefix, $env) as $name => $value) {
            $this->parameter($class, (string) $name, $value);
        }
        return $this;
    }

    /**
     * Retrieve parameters for an entry.
     *
     * @return array<string,mixed>
     */
    public function parametersFor(string $id): array
    {
        $id = DefinitionGuard::normalizeId($id);
        return $this->parameters[$id] ?? [];
    }

    /**
     * Retrieve parameters for a class, its binding target and the requested id
     * (id wins).
     *
     * @internal Runtime helper used by Container::build().
     *
     * $target is the binding target as the definition wrote it. When it spells
     * the concrete class differently (a class_alias() target, a case variant),
     * parameters configured under that spelling still apply instead of silently
     * falling back to the constructor default.
     *
     * @param class-string $class The declared name of the concrete class
     * @param string $id The service id being built
     * @param string|null $target The binding target as written, when it differs from $class
     * @return array<string,mixed>
     */
    public function allParametersFor(string $class, string $id, ?string $target = null): array
    {
        return DefinitionGuard::mergeConfiguredParameters($this->parameters, $class, $id, $target);
    }

    /**
     * Provide a callback to be applied after an entry has been instantiated.
     *
     * The closure is called as `$fn($instance, $container)`: the built
     * instance first, the container second. Callback parameters are not
     * autowired either.
     *
     * @param string|null $name A custom name for this callback. It can therefore be overwritten.
     */
    public function callback(string $id, Closure $fn, ?string $name = null): self
    {
        $id = self::writableId($id);
        DefinitionGuard::assertNotAlias($this->aliases, $id);
        // Use a stable key so merging definitions never renumbers callbacks. The
        // prefix keeps it apart from explicit names such as "5".
        $name ??= '#' . spl_object_id($fn);
        $this->callbacks[$id][$name] = $fn;
        return $this;
    }

    /**
     * Retrieve callbacks for an entry.
     *
     * @return array<string|int,Closure>
     */
    public function callbacksFor(string $id): array
    {
        $id = DefinitionGuard::normalizeId($id);
        return $this->callbacks[$id] ?? [];
    }

    /**
     * Retrieve callbacks for a class and all its ancestors.
     *
     * Order: interfaces (alphabetically), then parents (top to bottom), then the class itself.
     *
     * @internal Runtime helper used by Container::configure().
     * @param class-string $class
     * @return list<callable>
     */
    public function callbacksForClass(string $class): array
    {
        // Nothing to look up: skip the hierarchy entirely.
        if ($this->callbacks === []) {
            return [];
        }

        assert(class_exists($class));

        $hierarchy = ReflectionCache::classHierarchy($class);
        $allCallbacks = [];

        // 1. Interfaces (already sorted alphabetically by ReflectionCache)
        foreach ($hierarchy['interfaces'] as $interface) {
            $allCallbacks[] = array_values($this->callbacksFor($interface));
        }
        // 2. Parents (top-to-bottom)
        foreach (array_reverse($hierarchy['parents']) as $parent) {
            $allCallbacks[] = array_values($this->callbacksFor($parent));
        }
        // 3. Concrete class
        $allCallbacks[] = array_values($this->callbacksFor($class));

        return array_merge(...$allCallbacks);
    }

    /**
     * Configuration is keyed by constructor parameter names. Positional
     * variadic values have no meaningful key here; reject them instead of
     * letting PHP's array-key normalization hide the mistake.
     *
     * @template T
     * @param array<array-key,T> $params
     * @return array<string,T>
     */
    private static function namedParameters(array $params): array
    {
        $named = [];
        foreach ($params as $name => $value) {
            if (!is_string($name)) {
                throw new DefinitionException('Configured parameters must use named arguments.');
            }
            $named[$name] = $value;
        }
        return $named;
    }

    /**
     * Conflicting nested keys, without assuming how the caller formats them.
     *
     * @param array<string,array<array-key,mixed>> $current
     * @param array<string,array<array-key,mixed>> $incoming
     * @return list<array{0:string,1:string|int}>
     */
    private static function nestedKeyConflicts(array $current, array $incoming): array
    {
        $conflicts = [];
        foreach ($incoming as $id => $entries) {
            foreach (array_keys(array_intersect_key($entries, $current[$id] ?? [])) as $name) {
                $conflicts[] = [(string) $id, $name];
            }
        }
        return $conflicts;
    }

    /**
     * Normalize an id before storing anything under it. A class id must be
     * written as declared: checked in development only, since it may autoload.
     */
    private static function writableId(string $id): string
    {
        $id = DefinitionGuard::normalizeId($id);
        assert(
            DefinitionGuard::isCanonicalId($id),
            "Id `{$id}` names a class with a different case: use its declared name (`Foo::class`).",
        );
        return $id;
    }
}

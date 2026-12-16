<?php

declare(strict_types=1);

namespace Kaly\Di;

use Closure;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * A PSR-11 compliant dependency injection container.
 *
 * Instances are resolved lazily and shared: calling get() with the same id
 * always returns the same object. To create a fresh instance of a concrete
 * class, use the Injector.
 *
 * The class is final, like Definitions and Injector: customization goes
 * through Definitions (bind(), factories, callbacks, rebind(), alias(),
 * conventions), never through subclassing. The runtime API is deliberately
 * limited to ContainerInterface::get() and has(). Configuration lives in
 * Definitions and is only used at the composition root.
 *
 * @link https://github.com/devanych/di-container
 * @link https://github.com/capsulephp/di
 */
final class Container implements ContainerInterface
{
    private readonly Definitions $definitions;

    /**
     * @var array<string,true>
     */
    private array $building = [];

    /**
     * @var array<string,object>
     */
    private array $instances = [];

    public function __construct(?Definitions $definitions = null)
    {
        // Every container owns a configuration snapshot. The builder can keep
        // evolving and create other containers; objects registered as instances
        // are intentionally shared rather than cloned.
        $this->definitions = $definitions === null ? new Definitions() : clone $definitions;
    }

    /**
     * Finds an entry of the container by its identifier and returns it.
     *
     * @template T of object
     * @param string|class-string<T> $id
     * @return ($id is class-string<T> ? T : object)
     * @throws NotFoundExceptionInterface No entry was found for **this** identifier.
     * @throws \Psr\Container\ContainerExceptionInterface Error while retrieving the entry.
     */
    public function get(string $id): object
    {
        // Fast path: configuration is snapshotted, so a cached instance implies has($id)
        $cached = $this->instances[$id] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        // If no entry exists, get($id) MUST throw a NotFoundExceptionInterface.
        // locate() is read-only but may autoload or reflect the id: any failure
        // there is normalized so get() only ever throws PSR-11 exceptions. A
        // direct has() call is not wrapped and may surface the underlying error.
        try {
            $canonical = $this->locateEntry($id, []);
        } catch (\Throwable $e) {
            throw new ContainerException(
                "Unable to check `{$id}`, " . DefinitionGuard::exceptionDescription($e),
                0,
                $e,
            );
        }
        if ($canonical === null) {
            throw new ReferenceNotFoundException("`{$id}` is not set");
        }

        // One shared entry per id: `\Foo` and `foo` resolve as `Foo`. Only the
        // canonical key is cached, so a worker fed with many spellings cannot
        // grow the cache or duplicate the shared instance.
        return $this->resolveCanonical($canonical);
    }

    /**
     * Resolve a dependency when the container can provide it, or null when unavailable.
     *
     * Availability errors propagate raw like has(); resolution errors follow get().
     * Used by internal parameter resolution to avoid asking availability twice.
     *
     * @internal
     */
    public function resolveAvailable(string $id): ?object
    {
        $cached = $this->instances[$id] ?? null;
        if ($cached !== null) {
            return $cached;
        }
        $canonical = $this->locateEntry($id, []);
        return $canonical === null ? null : $this->resolveCanonical($canonical);
    }

    /**
     * Resolve a canonical id that locateEntry() has already reported available.
     */
    private function resolveCanonical(string $id): object
    {
        return $this->instances[$id] ?? $this->resolve($id);
    }

    /**
     * Build, configure and cache an entry that is known to exist and is not
     * cached yet.
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     */
    private function resolve(string $id): object
    {
        // Guard the whole resolution: factory closures, constructor and callbacks.
        // Rejected before the marker is set: a recursive call refused here must
        // not touch the marker owned by the outer call.
        if (array_key_exists($id, $this->building)) {
            $buildChain = implode(', ', array_keys($this->building));
            throw new CircularReferenceException(
                "Circular reference to `{$id}` in `{$buildChain}`: circular dependency or reentrant resolution; resolution must not suspend.",
            );
        }

        // Marker set before the try: the finally below only ever cleans the
        // marker of its own call.
        $this->building[$id] = true;

        try {
            $aliasTarget = $this->definitions->aliasFor($id);
            if ($aliasTarget !== null) {
                // An alias is a resolution frame too: canonical spellings can make
                // a target delegate back to this id without being an alias-cycle
                // detectable from the raw configuration map. The marker above is
                // therefore required before delegating. Configuration still runs
                // only on the target; the alias never gets callbacks of its own.
                // The catch blocks below already preserve the PSR-11 boundary:
                // a nested miss is a failure of this configured entry, not a
                // NotFound for the originally requested id.
                $instance = $this->get($aliasTarget);
                DefinitionGuard::assertMatchesClassId($instance, $id);
            } else {
                // A cached instance does not exist yet: build, configure and cache it
                $instance = $this->build($id);
                DefinitionGuard::assertMatchesClassId($instance, $id);
                // Callbacks run only once since instances are cached
                $this->configure($instance, $id);
            }
            // Nothing is cached before configure(): a failed resolution leaves
            // the failed service uncached (no rollback of already-built
            // dependencies, side effects or provided instances).
            $this->instances[$id] = $instance;

            return $instance;
        } catch (DefinitionException|CircularReferenceException|UnresolvableParameterException|ContainerException $e) {
            // Preserve our own exceptions, wrap any other (including third-party PSR ones)
            throw $e;
        } catch (ReferenceNotFoundException $e) {
            // has($id) already passed: this entry exists, a nested get() from a
            // factory, configured closure or callback did not. PSR-11 reserves
            // NotFoundExceptionInterface for the requested id itself.
            throw new ContainerException("Unable to create object `{$id}`: {$e->getMessage()}", 0, $e);
        } catch (\Throwable $e) {
            throw new ContainerException(
                "Unable to create object `{$id}`, " . DefinitionGuard::exceptionDescription($e),
                0,
                $e,
            );
        } finally {
            unset($this->building[$id]);
        }
    }

    /**
     * Returns true if the container can return an entry for the given identifier.
     *
     * `true` means:
     * - an explicit definition or binding,
     * - an existing interface matched by a naming convention,
     * - a concrete, instantiable, user-defined class (auto-wiring).
     *
     * Class ids are matched like PHP class names: case-insensitive, with or
     * without a leading backslash.
     *
     * Interfaces return false unless bound or matched by a convention, and a
     * convention match reports `true` even when the computed implementation
     * is missing: `get()` then fails explicitly instead of being masked by a
     * nullable default. Abstract classes therefore return false unless bound.
     * Internal PHP classes (PDO, DateTimeImmutable, ArrayObject...) and the
     * container itself are never auto-wired: they must be defined. For a
     * concrete class, `has()` only reports that the class itself is
     * instantiable: resolving its constructor arguments may still fail in
     * `get()`. An alias follows its target's availability; a circular alias
     * chain is existing configuration and fails explicitly in `get()`, like a
     * constructor cycle.
     */
    public function has(string $id): bool
    {
        return $this->locateEntry($id, []) !== null;
    }

    /**
     * The canonical id owning the shared instance for $id, or null when no
     * definition, alias target, convention or autowired class can provide it.
     *
     * A cyclic alias chain reports existing configuration, like a constructor
     * cycle does: get() then fails explicitly in the circular guard instead of
     * pretending that no entry was ever declared.
     *
     * @param array<string,true> $seen
     * @return string|null
     */
    private function locateEntry(string $id, array $seen): ?string
    {
        // A cached instance implies availability. Configuration is snapshotted at
        // construction, so this fast path can never disagree with the checks below.
        if (array_key_exists($id, $this->instances)) {
            return $id;
        }
        if ($this->definitions->has($id)) {
            $definitionId = DefinitionGuard::normalizeId($id);
            $canonical = $definitionId;
        } else {
            $class = ReflectionCache::canonicalName($id);
            if ($class === null) {
                return null;
            }
            if ($this->definitions->has($class)) {
                $definitionId = $class;
                $canonical = $class;
            } else {
                // Conventions only apply to existing interfaces; concrete classes
                // keep the autowiring path below untouched.
                if (ConventionRule::matches($this->definitions, $class) || self::isAutowirable($class)) {
                    return $class;
                }
                return null;
            }
        }

        // An alias is available only when its target is available. This applies
        // both to the exact spelling and to a spelling resolved through the
        // canonical class name, so case variants and class_alias() names cannot
        // bypass target validation.
        $target = $this->definitions->aliasFor($definitionId);
        if ($target === null) {
            return $canonical;
        }
        if (array_key_exists($definitionId, $seen)) {
            return $canonical;
        }
        $seen[$definitionId] = true;
        return $this->locateEntry($target, $seen) !== null ? $canonical : null;
    }

    /**
     * Never auto-wire the container internals (the container, matched with
     * is_a() so a class_alias() spelling of its final name is covered too,
     * or Definitions) nor internal PHP classes, which are values or
     * resources rather than services.
     *
     * @param class-string $class
     */
    private static function isAutowirable(string $class): bool
    {
        if (is_a($class, self::class, true) || $class === Definitions::class) {
            return false;
        }
        if (!ReflectionCache::isInstantiable($class)) {
            return false;
        }
        return !ReflectionCache::reflection($class)[0]->isInternal();
    }

    /**
     * Build the object matching an id.
     *
     * The cycle guard, exception normalization and instance caching are handled
     * by get(), which wraps the whole resolution process.
     *
     * @throws ContainerException
     */
    private function build(string $id): object
    {
        // By default, the id is a class...
        $class = $id;

        // ...but any id can be matched to a class or an object by a specific definition
        $definition = $this->definitions->expand($id, $this);
        if ($definition !== null) {
            // Can be an instance of something or the result of a closure
            // eg: 'app' => $app or 'app' => fn () => new App
            if (is_object($definition)) {
                return $definition;
            }

            // Can be an interface binding
            // eg: SomeInterface::class => MyClass::class
            $class = $definition;
        } elseif (($convention = ConventionRule::classFor($this->definitions, $id)) !== null) {
            // ...or an existing interface can be resolved by a convention.
            // Explicit definitions always win; overlapping conventions fail
            // inside classFor() instead of picking one silently.
            $class = $convention;
        }

        if (!class_exists($class)) {
            throw new ContainerException("Class `{$class}` does not exist");
        }

        [$reflection, $constructorParameters] = ReflectionCache::reflection($class);

        // Parameters are looked up under the declared class name, whatever
        // spelling the definition used (`\Foo`, `FOO`), under the target as
        // the definition wrote it (a `class_alias()` target keeps parameters
        // configured under the alias), and under the requested id, which wins
        // for service-specific overrides.
        $arguments = $this->resolveConstructorArguments($id, $reflection->getName(), $constructorParameters, $class);

        // Wrap any exception in a ContainerException
        try {
            /** @var object $instance */
            $instance = $reflection->newInstanceArgs($arguments);
        } catch (\Throwable $e) {
            throw new ContainerException(
                "Unable to create object `{$id}`, " . DefinitionGuard::exceptionDescription($e),
                0,
                $e,
            );
        }

        return $instance;
    }

    /**
     * Resolve constructor arguments using definitions and container lookups
     *
     * @param string $id The service id being built
     * @param class-string $class The concrete class being instantiated
     * @param string|null $target The binding target as the definition wrote it, when it differs from $class
     * @param \ReflectionParameter[] $constructorParameters
     * @return list<mixed>
     * @throws UnresolvableParameterException
     */
    private function resolveConstructorArguments(
        string $id,
        string $class,
        array $constructorParameters,
        ?string $target = null,
    ): array {
        // Gather explicitly defined parameters for this class/id
        $configured = $this->definitions->allParametersFor($class, $id, $target);
        if ($configured !== []) {
            $this->assertKnownParameters($id, $class, $configured, $constructorParameters, $target);
        }
        if ($constructorParameters === []) {
            return [];
        }

        $arguments = [];
        foreach ($configured as $paramName => $paramValue) {
            if ($paramValue instanceof Literal) {
                $arguments[$paramName] = $paramValue->value;
                continue;
            }
            if ($paramValue instanceof Closure) {
                try {
                    $arguments[$paramName] = $paramValue($this);
                } catch (UnresolvableParameterException $e) {
                    // A configured closure can resolve a nested service. Prefix
                    // the path with this configured parameter so it does not
                    // lose the outer frame.
                    throw $this->wrapUnresolvableParameter($e, $id, (string) $paramName);
                }
                continue;
            }
            $arguments[$paramName] = $paramValue;
        }

        // Final resolution (type-checks, defaults, nullability, auto-wiring).
        // Only UnresolvableParameterException needs handling here: it gains the
        // structured path. Anything else propagates to get(), which already
        // preserves Kaly exceptions and wraps the rest.
        try {
            return Parameters::resolveParameters($constructorParameters, $arguments, $this);
        } catch (UnresolvableParameterException $e) {
            // Rethrow with the exact Container error formatting, using the
            // immediate parameter name (not the nested one).
            throw $this->wrapUnresolvableParameter($e, $id, $e->getParameterName());
        }
    }

    /**
     * Reformat an unresolvable parameter error, prefixing the structured path
     * with this object and parameter:
     * `Root::$middle -> Middle::$leaf -> Leaf::$apiKey`.
     *
     * The immediate parameter name (not the nested one) keeps the message
     * faithful to the graph. Never derived from message text.
     *
     * The root diagnosis (the deepest cause's message: why the leaf
     * parameter could not be resolved, and what to inspect next) is exposed
     * once in this outer message, after the path, instead of only being
     * reachable through getPrevious(). Intermediate wrapper messages are
     * not embedded: they stay in the chain.
     */
    private function wrapUnresolvableParameter(
        UnresolvableParameterException $e,
        string $id,
        ?string $parameterName,
    ): UnresolvableParameterException {
        $segment = $parameterName !== null ? "{$id}::\${$parameterName}" : $id;
        $nestedPath = $e->getResolutionPath();
        $path = $nestedPath !== null ? "{$segment} -> {$nestedPath}" : $segment;
        $message = $parameterName !== null
            ? "Unable to create object `{$id}`, cannot resolve parameter: `{$parameterName}`"
            : "Unable to create object `{$id}`";
        if ($nestedPath !== null) {
            $message .= "\nPath: {$path}";
        }
        $rootMessage = DefinitionGuard::rootCause($e)->getMessage();
        if ($rootMessage !== '' && !str_contains($message, $rootMessage)) {
            $message .= "\n{$rootMessage}";
        }

        return new UnresolvableParameterException($message, 0, $e, $parameterName, $id, $path);
    }

    /**
     * Reject configured parameters that do not exist on the constructor.
     *
     * The constructor signature is already loaded, so this costs nothing and
     * needs no graph audit. It runs before configured closures are executed so
     * an already invalid configuration cannot trigger side effects.
     *
     * @param class-string $class
     * @param array<string,mixed> $configured
     * @param \ReflectionParameter[] $constructorParameters
     * @param string|null $target The binding target as written, shown in the error
     * @throws DefinitionException
     */
    private function assertKnownParameters(
        string $id,
        string $class,
        array $configured,
        array $constructorParameters,
        ?string $target = null,
    ): void {
        $available = array_values(array_map(
            static fn(\ReflectionParameter $p): string => $p->getName(),
            $constructorParameters,
        ));
        $unknown = array_values(array_diff(array_keys($configured), $available));

        if ($unknown === []) {
            return;
        }

        sort($unknown);
        // List every spelling the lookup covered, so an error never points at
        // an id the configuration does not mention.
        $described = DefinitionGuard::describeParameterOwner($class, $id, $target);
        throw new DefinitionException(sprintf(
            'Unknown configured parameter(s) for %s: %s. Available: %s.',
            $described,
            self::quoteList($unknown),
            self::quoteList($available),
        ));
    }

    /**
     * @param list<string> $names
     */
    private static function quoteList(array $names): string
    {
        if ($names === []) {
            return '(none)';
        }
        return implode(', ', array_map(static fn(string $name): string => "`{$name}`", $names));
    }

    /**
     * Call additional methods after instantiation.
     *
     * Callbacks are matched on the class hierarchy. Id-specific callbacks are
     * appended whenever the id is not already covered by that hierarchy, that
     * is for a custom id. A class id is always part of the hierarchy (see
     * assertMatchesClassId()): callbacksForClass() already collected its
     * callbacks and appending again would run them twice.
     *
     * @param object $instance The instance to configure
     * @param string $id Id in the container
     */
    private function configure(object $instance, string $id): void
    {
        $instanceClass = $instance::class;

        // Get callbacks defined for the class and its hierarchy (including interfaces)
        $callbacks = $this->definitions->callbacksForClass($instanceClass);

        // Id-specific callbacks unless the id is already covered by the hierarchy
        if ($id !== $instanceClass) {
            $hierarchy = ReflectionCache::classHierarchy($instanceClass);
            $covered = in_array($id, $hierarchy['interfaces'], true) || in_array($id, $hierarchy['parents'], true);
            if (!$covered) {
                $callbacks = [...$callbacks, ...array_values($this->definitions->callbacksFor($id))];
            }
        }

        foreach ($callbacks as $closure) {
            $closure($instance, $this);
        }
    }
}

# Architecture

Kaly DI is designed around three boundaries:

```text
Definitions ─────── Kaly-specific configuration, used at the composition root
      │
      ▼
Kaly resolution rules ── autowire concrete classes, resolve explicit bindings,
      │                   share every get() instance in this Container
      ▼
Container ───────── implements Psr\Container\ContainerInterface
      │             public runtime API: get() / has()
      ▼
application ─────── receives its dependencies directly, not the container

Injector ────────── standalone utility, depends only on ContainerInterface
```

## Core Components

The library is composed of six main classes:

1. **`Container`**: The primary runtime entry point. Implements `Psr\Container\ContainerInterface`. It manages shared instances and orchestrates the building process. Its only public methods are `get()` and `has()`.
2. **`Definitions`**: A fluent builder for container configuration (bindings, parameters, callbacks). Used at the composition root.
3. **`Parameters`** *(internal)*: A static helper using Reflection to analyze callables and match types with container entries.
4. **`Injector`**: A standalone utility for creating fresh instances and invoking callables. It depends only on PSR-11.
5. **`ReflectionCache`** *(internal)*: Caches immutable reflection metadata (constructor signatures and class hierarchy) for the duration of the process.
6. **`Reflection`** *(@api)*: Pure reflection helpers with no container dependency (`tryClass`, `getParameterTypes`, `getParameterScalarType`, `getParameterClassName`, `getParameterClassNames`, `getParameterClass`, `getClassName`, `getShortClassName`, `getClassNamespace`). Safe to use anywhere.

## Design Decisions

### Configuration and runtime boundaries

`Definitions` is Kaly's configuration API. It is used at the composition root to
describe bindings, parameters, factories, and callbacks.

`Container` implements `Psr\Container\ContainerInterface`, so code that needs to
consume a container can depend on the standard `get()` / `has()` interface rather
than on Kaly-specific runtime methods.

PSR-11 only defines how entries are retrieved; it does not define how identifiers
are named, how entries are built, or their lifecycle. Kaly deliberately adds its own
simple conventions on top: concrete class names can be autowired, abstractions must
be explicitly bound, and entries returned by `Container::get()` are shared for the
lifetime of that `Container` instance. See
[PSR-11](https://www.php-fig.org/psr/psr-11/).

Application services should normally receive their dependencies directly rather than
depend on the container itself.

### No subclassing

`Container` is final, like `Definitions` and `Injector`. The resolution
internals (identifier normalization, the cycle guard, PSR-11 exception
normalization, caching only after a successful configuration, cleanup after a
failure) are invariants the container owns; exposing them as overridable hooks
would make every internal change a compatibility risk for subclasses.

Every customization a subclass could provide is already declared ahead of
time in `Definitions`, at the composition root:

| Need                                              | Mechanism          |
| ------------------------------------------------- | ------------------ |
| Choose an implementation                          | `bind()`           |
| Provide a custom construction                     | `factory()`        |
| Configure an instance after construction          | `callback()`       |
| Intentionally replace a service                   | `rebind()`         |
| Share one instance across ids                     | `alias()`          |
| Declare naming conventions                        | `bindConvention()` |

If behavior must be added around the container itself, wrap it behind
`ContainerInterface` at the composition root rather than reproducing those
invariants.

### No reserved ids, no self-registration

The container never registers itself and no identifier is reserved. `stdClass`
follows the same rule as every internal PHP class: it is never autowired, but an
application can provide an explicit instance if it really needs one. Every id is
ordinary, including `ContainerInterface`:

```php
$container->has(ContainerInterface::class); // false
$container->get(ContainerInterface::class); // ReferenceNotFoundException
```

`ContainerInterface` is an ordinary id: declare it explicitly and you get it back,
otherwise it is not found.

```php
$definitions->instance(ContainerInterface::class, $someContainer);
```

Factories and callbacks receive the container as an explicit argument of the
composition code:

```php
$definitions->factory(
    Foo::class,
    fn (ContainerInterface $c) => new Foo($c->get(Bar::class)),
);
```

### The resolver can provide the current container

Parameter resolution is a separate concern from container entries. When a constructor
or callable parameter is typed exactly `Psr\Container\ContainerInterface`, the resolver
provides the container it is currently using. This is what lets
`$container->get(Injector::class)` work, since `Injector` requires a container:

```php
$container = new Container();

$injector = $container->get(Injector::class); // new Injector($container)
```

This is a deterministic resolver capability, not a hidden service: there is no name
lookup and no guessing. It matches only the exact `ContainerInterface` type (never a
concrete container class), and an explicit `ContainerInterface` definition wins over
it. Application services should still receive their dependencies directly rather than
depend on the container itself.

### `get()` resolves services, `make()` instantiates classes

`Container::get()` resolves an entry using Kaly's container rules and returns the
shared instance associated with that identifier.

`Injector::make()` creates a fresh instance of a concrete class. It does not read
Kaly `Definitions` for the class being created and does not populate the container's
shared-instance cache.

### The resolution contract

Resolution is intentionally predictable: Kaly DI does not guess dependencies or
lifecycle beyond what was explicitly requested.

```text
get(Foo::class)
    => resolve Foo as a container service
    => configured by Definitions
    => shared for this Container instance

make(Foo::class)
    => instantiate a fresh concrete Foo
    => explicit arguments win
    => missing object dependencies come from PSR-11
    => Definitions for Foo itself are not applied

new service definition
    => bind() / instance() / factory()

naming convention
    => bindConvention(), computed on demand, no scan
    => explicit definition wins; several matches fail

duplicate definition
    => fail
    => never silently override

intentional replacement
    => rebind()
    => existing definition required
    => parameters and callbacks intentionally preserved

merge()
    => additive composition
    => conflicts fail before mutation

invalid arguments (unknown name, double assignment,
surplus positional without variadic, positional after named)
    => fail before anything is resolved
    => never silently drop or invent an argument

unresolved required value
    => fail
    => never invent or coerce a value

ambiguous object candidates (several non-builtin types offered by has())
    => fail, explicit argument required
    => candidates are never built to disambiguate

failed resolution (factory, constructor, callback)
    => the failed service is not cached
    => the next get() retries that service; no rollback of
       already-built dependencies, side effects or provided instances
```

This contract is the acceptance criterion for future features: anything that would
require guessing a dependency, a scope or a lifecycle is out of scope unless it is
explicitly configured. The corresponding user-visible invariants are locked by
`tests/ContractTest.php`.

### Nullable and optional dependencies

A nullable type or a default value does not opt a parameter out of autowiring:
the default is a fallback, not a preference for `null`.

```php
public function __construct(?Logger $logger = null) {}
```

The usual precedence applies:

1. a configured parameter wins, including an explicit `null`;
2. otherwise, an available candidate (`has()`) is resolved and injected, including
   an autowirable user class;
3. otherwise, the default value is used, then `null`;
4. if the candidate exists but cannot be built, the error propagates: there is no
   silent fallback to the default.

So `?Logger $logger = null` receives a `Logger` whenever `Logger` is autowirable.
Interfaces and internal PHP classes are not autowired, so they fall back to the
default unless defined. To keep the dependency `null`, configure it:

```php
$definitions->parameter(Service::class, 'logger', null);
```

A union with several available candidates is still ambiguous, even with a default
value.

An intersection type (`Foo&Bar`) is never autowired, even when every member
interface is available: only a single named type can be a candidate. Provide an
explicit value satisfying the whole intersection — it is validated against both
members, like any explicit argument.

### Container lifetime

A container's lifetime is the lifetime of its shared services: every entry returned
by `get()` is cached for as long as the container instance lives. Whether an
entry is shared therefore depends on how long its container lives.

For long-running workers, the recommended model is a single shared application
container serving the whole process:

```php
$container = new Container($definitions);

// get() services stay shared for the lifetime of this container
```

Request-scoped state never lives on those shared services: it is passed
explicitly to fresh objects built with `Injector::make()`. See
[async](./async.md).

When request isolation is required instead, create a new container per request:

```php
foreach ($requests as $request) {
    $container = new Container($definitions);
    // each container owns its own cache of shared services
}
```

`ReflectionCache` is process-wide: recreating a container does not throw away the
reflection cost, it only resets the service cache.

Every container owns a snapshot of its `Definitions` as they existed when the
container was constructed. The builder remains mutable and can create further
containers with an adjusted configuration. PHP arrays isolate those snapshots
through copy-on-write; objects registered with `instance()` are intentionally
shared rather than cloned.

Whether an entry is shared *between* containers depends on how it was declared:

```php
// an object is stored in Definitions: shared between all containers built from them
$definitions->instance(Foo::class, new Foo());

// a factory closure produces one instance per container, at first get()
$definitions->factory(Foo::class, fn () => new Foo());
```

Callbacks are part of each container's configuration snapshot, but a shared
`instance()` remains one object: every container applies its own callbacks to
that same object on first resolution. Their mutations are therefore visible
across containers. Use a factory when each container needs a distinct object.

### `has()` reports known or instantiable entries

`Container::has($id)` returns true for:

- an explicit definition or binding,
- a concrete, instantiable, user-defined class (auto-wiring).

Interfaces therefore return `false` unless they are bound or matched by a
`bindConvention()` rule (a match reports `true` even when the computed
implementation is missing, so `get()` fails explicitly). Abstract classes
return `false` unless bound.
Internal PHP classes (`PDO`, `DateTimeImmutable`, `ArrayObject`...) and the
container itself are never auto-wired: they are values or
resources rather than services, and must be defined. A parameter typed
`?\DateTimeImmutable $now = null` therefore falls back to its default unless
`DateTimeImmutable` is defined.

Ids have one canonical form, applied both when registering (`bind()`, `instance()`, `factory()`,
`rebind()`, `alias()`, `parameter()`, `callback()`) and when resolving:

- a leading backslash is always dropped: `'\Foo'` is `'Foo'`, `'\app.cache'` is
  `'app.cache'`;
- `get('foo')` resolves to the definition and shared instance of `Foo` (PHP class
  names are case-insensitive);
- definitions must name a class as declared. Writing a namespaced class id with a
  different case (`'app\foo'`) fails an assertion with eager registration assertions enabled: use `Foo::class`.
  A short id such as `'closure'` stays a free custom id, matched exactly.

An entry registered under a class or an interface (its exact declared name) must
produce an instance of it, whatever its form (factory, object or class name):
`get()` honors `class-string<T>`. Otherwise it throws a `DefinitionException`; class
names and objects are already rejected at registration in development. To map an
id to an unrelated class, use a custom id (`'app.logger'`).

`NotFoundExceptionInterface` is only thrown for the requested id itself. When a
factory, a configured closure, a callback or the type check of an alias id looks
up a missing entry, the outer `get()` throws a `ContainerException` with the
original exception as previous, so a PSR-11 consumer never mistakes it for a
missing entry.
For concrete classes, `has()` reports whether the class itself is instantiable;
constructor resolution may still fail when `get()` is called.

For parameter resolution, `has()` means "a candidate is available": a single
candidate is resolved with `get()`, while several candidates make the parameter
ambiguous instead of picking one (see [the resolution contract](#the-resolution-contract)).

A direct `has()` call is raw: if checking the id fails (for instance an
autoloader throwing), the error surfaces as-is. Inside `get()`, the same check
is wrapped in a `ContainerException` (original error as `previous`), so `get()`
only ever throws PSR-11 exceptions. The same normalization applies to the type
check of an alias id, which may autoload that id after the target has already
been resolved: an autoloader that throws — or that looks up a missing entry of
its own through the container — is wrapped in a `ContainerException` with the
original error as `previous`, never reported as the alias being missing. One
exception to that rule: an error that already implements
`ContainerExceptionInterface` keeps its type — it is already PSR-11-normalized,
and wrapping it would only hide the concrete problem.

### Resolution failures leave no partial state for the failed service

Nothing is cached before the instance is fully built *and* configured: if a
factory, a constructor or a callback throws, that service is not marked and not
cached. The next `get()` retries its resolution — factory included — so factories
and callbacks must be idempotent. There is no rollback of what the failed attempt
already produced: dependencies built earlier in the chain stay cached, side
effects persist, and an instance provided directly stays as it was left. The
cycle guard marks each call individually and only clears its own marker: a
recursive call rejected by the guard never disturbs the outer call's marker.
A service requested while it is already being resolved throws a
`CircularReferenceException` showing the resolution chain: without the guard,
a cycle would recurse until resources run out instead of failing immediately
with an understandable error. Since resolution must stay synchronous, a
forbidden suspension during construction surfaces through the same guard.
See [async](./async.md).

### No Attributes or Annotations

Kaly DI intentionally avoids "magic" attributes. This keeps domain code completely
decoupled from the DI infrastructure. All wiring is done in PHP code, which is easier
to debug, refactor, and type-check.

An attribute describes a property of the class; a binding describes how the
application assembles its components. `#[BindTo(PaymentGateway::class)]` on two
implementations is immediately contradictory, and resolving that contradiction
requires priorities, profiles or overrides — a second `Definitions` in
disguise. Naming conventions answer the repetitive part without moving
composition decisions into the classes, and explicit configuration keeps every
exception.

This is a design decision, not a pending feature: no attribute scan, no
build-time code generation and no generated container are planned for 1.x.

### Environment Parameter Conventions

`EnvParameters` maps constructor parameters to environment variables. It is a
composition helper, not a resolver feature:

- the mapper is pure when given an explicit array; `$_ENV` and `getenv()` are
  read only when the source is omitted;
- it runs at composition and registers ordinary parameters, so the resolution
  rules, the sharing model and the exception hierarchy are unchanged;
- it never loads a `.env` file, reads `$_SERVER`, calls `putenv()` or keeps the
  environment around;
- conversions are strict and canonical. The mapper validates the
  representation of the configuration, not its business validity: an empty API
  key is a valid string, and the service enforces its own invariants.

The naming convention and the conversion table are behavioral contracts; see
[Configuration](./configuration.md). The mapper ignores what it does not own
(objects, arrays, enums, complex unions) and fails explicitly on what it owns
but cannot honour (invalid values, colliding names, bad prefixes).

### Configuration Errors and Assertions

Kaly DI separates two kinds of checks:

- **Unconditional configuration invariants** throw a `DefinitionException`
  regardless of assertion settings: duplicate ids, `merge()` collisions,
  unknown rebind/remove ids, and illegal factory results. They are already known and
  cheap to check.
- **Invalid arguments and unsupported signatures** are rejected regardless of
  assertion settings. `Injector` throws an `InvalidArgumentException` before
  resolving dependencies when argument names, positions or types are invalid,
  or when the signature declares a by-reference parameter. `Container::get()`
  throws a `DefinitionException` for unknown configured parameter names before
  evaluating configured closures. A service factory has already run when its result is validated. Type mismatches and by-reference
  parameters are checked after the configured closures run and reach
  the caller as a `ContainerException` wrapping the `InvalidArgumentException`.
- **Checks that may autoload or reflect code the runtime might never use** (class
  existence, binding compatibility) use PHP `assert()`. They give feedback during
  development (`zend.assertions = 1`) and cost nothing in production
  (`zend.assertions = -1`). Each builder can also opt out of
  [eager registration assertions](definitions.md#eager-registration-assertions).

A missing id still throws a `ReferenceNotFoundException` at resolution time.

### No ahead-of-time graph audit

Kaly deliberately does not validate the whole graph before building the container.
Resolving only what is actually used is a feature: services that are never requested
are never autoloaded, reflected or instantiated. The composition is instead validated
by tests that build each real configuration and resolve its real entry points. This
covers the compositions and entry points actually exercised, without maintaining a
parallel static resolver that could drift from runtime behavior.

### No Native Lazy Objects

While PHP 8.4 introduced native Lazy Objects, Kaly DI explicitly chooses not to
implement them. The container focuses on modern, long-running architectures (like
FrankenPHP, Swoole, or RoadRunner) where applications boot once and services are
resolved and cached in memory. Because singletons are already kept alive, the
boot-time performance benefit of lazy loading is negligible.

Services are still built lazily, on the first `get()` that requests them — not
eagerly at boot. Only that requested construction is immediate: asking for a
service builds it (and its dependencies) right away, which fails fast on
misconfigured graphs. See [async](./async.md) for blocking initialization at
boot versus lazy construction.

## Exception Hierarchy

All library exceptions implement `Psr\Container\ContainerExceptionInterface`.
`ReferenceNotFoundException` additionally implements `NotFoundExceptionInterface`
(which itself extends `ContainerExceptionInterface`).

- **`DefinitionException`**: Invalid configuration or composition (duplicate
  ids, merge collisions, invalid rebind/remove operations, illegal factory results). Extends
  `LogicException` and implements `ContainerExceptionInterface`, since it can surface
  from `Container::get()`.
- **`ContainerException`**: General container error.
- **`ReferenceNotFoundException`**: Thrown when a service id is requested but not found.
- **`CircularReferenceException`**: Thrown when a dependency chain loops back on itself — or when a service is requested reentrantly while already being resolved. Resolution must stay synchronous (see [async](./async.md)).
- **`UnresolvableParameterException`**: Thrown when a required parameter cannot be resolved.

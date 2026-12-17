# Definitions

The `Definitions` object configures the dependency injection container at the
composition root. It maps identifiers to constructions, object instances,
factories and aliases, and declares constructor parameters plus post-construction
callbacks.

```php
use Kaly\Di\Definitions;

$definitions = Definitions::create()
    ->factory(\PDO::class, fn () => new \PDO('sqlite::memory:'))
    ->bind(LoggerInterface::class, FileLogger::class, ['path' => '/var/log/app.log'])
    ->callback(FileLogger::class, fn (FileLogger $logger) => $logger->open());
```

`Definitions::create()` takes no definition array: registration is explicit, so
the operation performed by each entry is visible at the call site.

## Registering Services

There are four service-registration primitives:

```php
$definitions
    ->bind(LoggerInterface::class, FileLogger::class) // construct FileLogger for this id
    ->instance(ClockInterface::class, $clock)          // use this existing object
    ->factory(\PDO::class, fn () => new \PDO($dsn))   // build on first use
    ->alias('logger', LoggerInterface::class);         // share another service identity
```

The identifier is usually a class or interface name, but it can be any unique
string.

### `instance()`: an existing object

`instance()` provides an object as-is. Every container created from the same
definitions shares that object; it is not cloned when a container snapshot is
created.

```php
$definitions->instance(\PDO::class, new \PDO('sqlite::memory:'));
```

A closure is an object like any other. Registering a closure with `instance()`
means **the closure itself is the service**, not a factory:

```php
$handler = fn (Request $request): Response => new Response();
$definitions->instance('app.handler', $handler);
```

### `factory()`: a deferred construction

A factory is executed the first time the id is requested by `get()`, and its
object result is then shared. The closure receives the container as its **only**
argument: factory parameters are never autowired, so `fn (App $app)` fails —
declare the parameter as the container and fetch services explicitly.

Type the parameter as `Kaly\Di\Container` when you fetch services from it: that
is the actual argument, and its `get()` is generic-typed, so `$c->get(App::class)`
keeps the type of `App`. The PSR `ContainerInterface` also works (the closure
then accepts a wider type), but its `get()` returns `mixed`, which loses that
typing.

```php
use Kaly\Di\Container;

$definitions->factory(LoggerInterface::class, function (Container $c): LoggerInterface {
    return new FileLogger($c->get(Config::class)->logPath);
});
```

When a factory needs application state rather than a service it builds, register
that state in the container once and fetch it from the factory — for instance
Kaly's `App`, registered by the application itself:

```php
// $definitions->instance(App::class, $app); // at the composition root

$definitions->factory(RendererInterface::class, static fn (Container $c): RendererInterface =>
    new TemplateRenderer(debug: $c->get(App::class)->isDebug()),
);
```

A factory must return an object. Returning a class-string is rejected: class
construction is expressed with `bind()`, not hidden inside a second implicit
resolution phase. Returning a scalar, `null` or any other non-object is a
`DefinitionException` once the factory runs.

### `bind()`: an independent construction

Use `bind($abstract, $concrete)` to choose the concrete class constructed for an
interface, an abstract class, or a custom service id.

```php
$definitions->bind(UserRepositoryInterface::class, SqlUserRepository::class);
$definitions->bind(AbstractHandler::class, LoggingHandler::class);
$definitions->bind('app.cache', MyCache::class);
```

The optional third argument is an array of named constructor arguments for the
service id. Each value follows the same rules as [`parameters()`](#setting-parameters).

The concrete class must be compatible with a class or interface id.
Configuration stays explicit: there is no "single interface" auto-detection.

`bind()` means **"when this id is requested, build `$concrete` for this id"**.
It does not mean that the id is an alias of the `$concrete` entry. The two ids
are resolved and cached independently:

```php
$definitions->bind(FooInterface::class, Foo::class);

$a = $container->get(FooInterface::class);
$b = $container->get(Foo::class);

$a === $b; // false: two distinct shared instances
```

A service id can only be defined once. Registering the same id twice throws a
`DefinitionException`; use `rebind()` or `remove()` when replacement is
intentional (see [Replacing a Definition](#replacing-a-definition)).

### `alias()`: a shared identity

When several ids name the very same service, use `alias()`:

```php
$definitions
    ->factory(Foo::class, fn () => new Foo())
    ->alias(FooInterface::class, Foo::class);

$container->get(FooInterface::class) === $container->get(Foo::class); // true
```

`get(alias)` delegates to `get(target)`: the target is built and configured
exactly once. The target may be an explicit definition, another alias, a service
matched by a convention, or a concrete autowirable class. It can also be
registered later: target availability is validated when the alias is resolved,
which permits forward references in a composition.

Aliases cannot carry their own parameters or callbacks, and alias cycles
between declared ids are rejected at registration. A cycle that only appears
after class-name canonicalization (a case variant or `class_alias()`) cannot
be detected from the raw map: with eager assertions enabled, a non-canonical
namespaced alias id or target is rejected at registration with an
`AssertionError`; when stored (assertions disabled, or a short global or
`class_alias()` spelling), resolution reports it as a
`CircularReferenceException`. If the alias itself names a class or an
interface, the target object must be compatible with it when resolved.

> A factory that returns another entry still works, but it is **not** an alias:
> the returned object is configured again for the factory id, so its callbacks
> can run a second time. Use `alias()` when you want a true alias.

### `bind()` vs `alias()`

In short: `bind()` **chooses an implementation**, `alias()` **shares an identity**.

|                                        | `bind(Interface, Concrete)`                      | `alias(Interface, Concrete)`            |
| -------------------------------------- | ------------------------------------------------ | --------------------------------------- |
| Resolution                             | Builds `Concrete` for the `Interface` id         | Delegates to `get(Concrete)`            |
| Identity                               | Distinct instance                                | Same instance                           |
| Definition (factory) set on `Concrete` | Ignored                                          | Used                                    |
| Parameters                             | Those of `Concrete`, overridable for `Interface` | Those of the target only                |
| [Callbacks](#registering-callbacks)    | Follow the object's class hierarchy, including `Interface` | Those of the target, run once |

Both are useful. `bind()` lets two interfaces share an implementation class
with independent instances and configurations; `alias()` expresses that they
are the very same service.

#### Pitfall: a factory on the concrete class is not used by `bind()`

`bind()` only maps an id to a class name. It never looks up the definition of
that class, so a factory registered for the concrete class is **not** used:

```php
use Psr\Container\ContainerInterface;

$definitions
    ->factory(DatabaseTaskDispatcher::class, fn (ContainerInterface $c) => new DatabaseTaskDispatcher(
        $c->get(TaskStore::class),
        $c->get(TaskRegistry::class),
    ))
    ->bind(TaskDispatcher::class, DatabaseTaskDispatcher::class);

// Autowires a new DatabaseTaskDispatcher: the factory above is ignored,
// and the instance differs from get(DatabaseTaskDispatcher::class).
$container->get(TaskDispatcher::class);
```

This is intentional. If `bind()` switched to `get(Concrete)` whenever a
definition exists, merely adding a definition (possibly in another module, after
the `bind()`) would silently turn two independent instances into a shared one.

When the factory should be used, define it once under a canonical id and alias
the other ids to it:

```php
$definitions
    ->factory(DatabaseTaskDispatcher::class, fn (ContainerInterface $c) => new DatabaseTaskDispatcher(
        $c->get(TaskStore::class),
        $c->get(TaskRegistry::class),
    ))
    ->alias(TaskDispatcher::class, DatabaseTaskDispatcher::class)
    ->alias(ScheduledTaskDispatcher::class, DatabaseTaskDispatcher::class);
```

If the concrete class does not need to be requested directly, the factory can
also live under one of the interfaces, with the other ones aliased to it.

## Binding by Convention

When many interfaces map to implementations by name, `bindConvention()` derives
the binding on demand instead of enumerating every pair:

```php
$definitions->bindConvention(
    'App\\{module}\\Domain\\{name}',
    'App\\{module}\\Infrastructure\\Doctrine{name}',
);
```

A request for `App\Booking\Domain\Appointments` then builds
`App\Booking\Infrastructure\DoctrineAppointments`, with no directory scan, no
class list and no compilation. Only two placeholders exist: `{module}` (one or
more namespace segments) and `{name}` (a single segment). `{name}` is mandatory
in the source template, each variable is captured at most once, and the target
may only reuse captured variables.

The rules are deliberately narrow:

- Only existing interfaces are eligible. A concrete class in `Domain` keeps its
  normal autowiring; abstract classes still need an explicit `bind()`.
- A convention never creates an explicit definition: an explicit `bind()` for
  the same interface wins naturally, with no conflict and no `rebind()` needed.
- An identical source template cannot be declared twice. Overlapping templates
  are allowed, but when several match the same requested interface, resolution
  fails instead of picking one silently: bind that interface explicitly.
- The computed class must exist, implement the interface, be instantiable and
  user-defined; otherwise `get()` throws an error naming the convention used.
- `has()` returns `true` for a matched interface even when the computed class
  is missing, so a nullable dependency cannot silently mask a naming mistake —
  just like an explicit binding whose construction fails.
- Lifecycle matches `bind()`: the interface id and the concrete class id are
  two distinct shared instances. For several interfaces sharing one instance,
  use explicit `alias()` entries instead.

## Setting Parameters

You can explicitly provide values for constructor parameters.

```php
$definitions
    ->parameter(MyClass::class, 'apiKey', 'your-api-key')
    ->parameters(MyClass::class, debug: true, retries: 3);
```

`parameters()` and `defaults()` use native PHP named arguments.
Their fixed parameter is named `$__id` so application parameters can normally
use any application-level name. Positional values are rejected: without a name,
they cannot be matched to a constructor parameter. The only collision is a
constructor parameter literally named `$__id`; use the singular
`parameter($id, '__id', $value)` for that exceptional case.

When the values follow an environment naming convention, derive them instead
of listing them: `parametersFromEnv()` maps the constructor parameters to
`PREFIX_PARAMETER_NAME` variables and validates the conversions. See
[Configuration](./configuration.md#derive-parameters-from-the-environment).

```php
$definitions->parametersFromEnv(MyClass::class, 'APP');
```

### Defaults

`defaults()` completes missing parameters with the same named-argument
ergonomics. Existing keys are never replaced, including keys explicitly set to
`null`:

```php
$definitions
    ->parameters(Mailer::class, host: 'localhost')
    ->defaults(Mailer::class, host: 'default-host', port: 587, timeout: 30);

// host stays 'localhost'; port and timeout are added.
```

Missing keys are checked only on the given id. The added values become ordinary
parameters, not a separate fallback layer. For example:

```php
$definitions
    ->parameters(SmtpMailer::class, host: 'smtp.example.com')
    ->bind(MailerInterface::class, SmtpMailer::class)
    ->defaults(MailerInterface::class, host: 'localhost');

// get(MailerInterface::class) uses 'localhost'; get(SmtpMailer::class) uses 'smtp.example.com'.
```

### Parameter lookup

Configured parameters apply only when the container constructs the class, not
when it uses a factory or a provided instance. [`Injector::make()`](./injector.md)
ignores this configuration for the class it builds; pass explicit arguments instead.

When an id is bound to a class, parameters can be declared for either the id or
the concrete class. The id takes precedence. Pass the named values directly to
`bind()` when they belong to that binding. A later `parameters()` or
`parameter()` call for the same id can add or replace values.

A configured value always wins, `null` included. This is how to keep an optional
dependency such as `?Logger $logger = null` empty: without configuration it is
autowired when possible (see
[Nullable and optional dependencies](./architecture.md#nullable-and-optional-dependencies)).

### Configured closures are lazy; literal closures are explicit

A closure configured as a constructor parameter is evaluated when the consuming
object is built. It receives the container as its only argument, is not
autowired, has no cache of its own, and its result is used as-is:

```php
use Psr\Container\ContainerInterface;

$definitions->parameters(
    Pipeline::class,
    debug: true,
    middlewares: static fn (ContainerInterface $c) => [
        $c->get(AuthenticationMiddleware::class),
        $c->get(AuthorizationMiddleware::class),
    ],
);
```

This evaluation applies consistently to `parameter()`, `parameters()`,
`defaults()` and parameter arrays passed to `bind()`.

At resolution, unknown parameter names cause a `DefinitionException` before
any configured closure runs. The message lists unknown and available names.
The container validates the constructor signature and argument types after
evaluating the closures. Failed services are not cached, and side effects are
not rolled back.

When the constructor must receive the closure itself, wrap it in `Literal`:

```php
use Kaly\Di\Literal;

$handler = fn (Request $request): Response => new Response();
$definitions->parameter(Router::class, 'handler', new Literal($handler));
```

`Literal` is unwrapped once and its content is transmitted as-is, without
recursion. Container closure evaluation belongs only to constructor parameters
configured in `Definitions`; the `Injector` keeps its independent semantics and
never performs it.

### Resolution Errors

When a required parameter cannot be resolved, the message names the **immediate**
parameter of the object being built (not the deepest one), and the full chain is
available structurally:

```text
Unable to create object `App\Root`, cannot resolve parameter: `middle`
Path: App\Root::$middle -> App\Middle::$leaf -> App\Leaf::$apiKey
```

`UnresolvableParameterException` exposes `getObjectId()`, `getParameterName()`
and `getResolutionPath()`; the path is built from the cause chain, never parsed
from messages. Only the outermost exception carries the complete path, inner
ones carry their own suffix.

## Registering Callbacks

Callbacks configure objects after they are instantiated.

```php
$definitions->callback(MyService::class, function (MyService $service) {
    $service->initialize();
});
```

Callbacks can be registered for:

- a specific class or service id,
- an implementation of an interface,
- an inheritance from a parent class.

If multiple callbacks apply, they are executed in a deterministic order:
interfaces (alphabetically), then parents (top to bottom), then the concrete
class, and finally id-specific callbacks.

A callback receives the instance, then the container:

```php
use Psr\Container\ContainerInterface;

$definitions->callback(MyService::class, function (MyService $service, ContainerInterface $c) {
    $service->setup($c->get(Config::class));
});
```

A callback can be named. Registering another callback with the same name
replaces it explicitly:

```php
$definitions->callback(MyService::class, $configure, 'configure');
```

Unnamed callbacks use a stable internal key so merging never renumbers them.

## Inspecting Configuration

`Definitions` readers inspect configuration; they never resolve services. In
particular, `definitionFor('alias')` returns null because an alias is not a
service definition. A factory closure and a closure registered as a service
with `instance()` are both returned by `definitionFor()` as a `Closure`; the
reader does not distinguish the two.

```php
$definitions->has(Mailer::class);              // explicit definition or alias
$definitions->serviceIds();                    // service ids and aliases, for diagnostics/composition
$definitions->definitionFor(Mailer::class);    // class-string, object, factory closure or null
$definitions->aliasFor('mailer');              // target id or null
$definitions->parametersFor(Mailer::class);    // configured constructor values
$definitions->callbacksFor(Mailer::class);     // callbacks explicitly registered for this id
```

Use the container when the question is resolution (`$container->has()` or
`$container->get()`), not configuration inspection.

## Composition

### Merging

You can split definitions across multiple files and merge them. Merging is
**additive, strict and atomic**. Nothing is mutated when a conflict exists.

```php
$definitions1 = Definitions::create()->bind('repository', UserRepository::class);
$definitions2 = Definitions::create()->bind('mailer', Mailer::class);
$definitions1->merge($definitions2); // ok: disjoint ids
```

A collision is rejected even when both sides declare the exact same value,
because two modules would own the same decision. Collisions include:

- duplicate service ids, whether values or aliases,
- the same parameter name contributed twice for the same id,
- the same callback key contributed twice for the same id,
- the same convention source template declared twice.

Complementary contributions remain allowed: two modules can configure different
parameters or distinct callbacks for the same service. A failed `merge()` leaves
the target definitions completely unchanged — services, aliases, parameters,
callbacks and conventions alike.

### Replacing a Definition

`rebind()` deliberately replaces an existing service definition while keeping
its constructor parameters and callbacks. It requires the id to already be
defined.

```php
$definitions = applicationDefinitions();

// For a test, a demo, or a separate runtime: start from the real graph and
// intentionally swap one service.
$definitions->rebind(MailerInterface::class, FakeMailer::class);
```

A class-string means a new independent construction, as with `bind()`. An object
is used as the replacement instance, as with `instance()`:

```php
$definitions->rebind(MailerInterface::class, FakeMailer::class);    // class name
$definitions->rebind(ClockInterface::class, new FrozenClock($now)); // object
```

A closure is an object, so it is the replacement service itself rather than a
factory. To replace a definition with a factory, remove the id and register the
factory explicitly:

```php
$definitions
    ->remove(HttpClientInterface::class)
    ->factory(HttpClientInterface::class, fn () => new FakeHttpClient());
```

`remove()` deletes the definition, alias, parameters and callbacks owned by
that exact id, even if it has only parameters or callbacks. Removing an unknown
id is an error. Aliases pointing to that id are not removed; they still resolve
if the target is available. An autowirable class can still be built after its
explicit definition is removed.

Rebinding an id that does not exist is an error, not a new definition: use
`bind()`, `instance()` or `factory()` for that.

> Use `rebind()` to replace the service for all consumers in a new container,
> such as for a test or a separate runtime. To give just one consumer a
> different dependency **inside the same container**, configure that consumer
> explicitly instead:
>
> ```php
> $definitions->parameters(
>     MyService::class,
>     mailer: fn (ContainerInterface $c) => $c->get(FakeMailer::class),
> );
> ```

## Configuration Snapshots

A `Definitions` object remains mutable after a container is created. Each
container owns a snapshot of the configuration as it existed at construction
time. Changes to the definitions, including `rebind()` and `remove()`, affect
only containers created later, even if the service has not yet been resolved:

```php
$production = $definitions->createContainer();

// Adjust the composition for a test or another runtime.
$definitions->rebind(ClockInterface::class, new FrozenClock($now));

$testing = $definitions->createContainer();
```

Configuration arrays are isolated by PHP's copy-on-write semantics. Service
caches belong to each container. Objects registered with `instance()`, objects
captured by factories, and objects captured by configured closures remain
naturally shared; they are not cloned.

Callbacks follow the same distinction. Each container applies the callbacks
from its own snapshot when it first resolves an entry. When the entry is a
shared `instance()`, those callbacks therefore run once per container on the
same object, and their mutations are visible across containers. Use a factory
when each container must configure a distinct object.

This replaces the previous locking lifecycle without introducing a snapshot
architecture: the snapshot is simply a clone made by the `Container`
constructor.

### Creating the Container

`createContainer()` is a convenience for the end of a fluent chain:

```php
$container = Definitions::create()
    ->factory(PDO::class, fn () => new PDO('sqlite::memory:'))
    ->createContainer();
```

It is equivalent to `new Container($definitions)`.

## Configuration Errors and Assertions

Kaly DI puts each check where its cost is reasonable.

**Unconditional configuration invariants** always throw a `DefinitionException`,
whether or not assertions are enabled. They are already known and cheap to
check, and require no autoloading or reflection:

- defining the same id twice,
- configuring an alias directly,
- an alias cycle between declared ids,
- a `merge()` collision,
- rebinding or removing an unknown id,
- a factory returning a non-object once it has been executed.

```php
$definitions->bind(FooInterface::class, Foo::class);
$definitions->bind(FooInterface::class, OtherFoo::class);
// DefinitionException: Service `FooInterface` is already defined.
```

**Development checks** such as class existence and binding compatibility at
registration use PHP `assert()`. They give immediate feedback in development
(`zend.assertions = 1`) and are disabled in production (`zend.assertions = -1`).
Argument types are validated at resolution in both modes.

`DefinitionException` extends `LogicException` and also implements the PSR-11
`ContainerExceptionInterface`, because it can surface from `Container::get()` —
for instance when a factory returns an illegal value.

### Eager registration assertions

With PHP assertions enabled, registering a service can autoload its class even
if the application never requests it. To keep PHP assertions active elsewhere
while skipping these checks, use either form below.

```php
$definitions = Definitions::create(eagerAssertions: false);
// Equivalent constructor form
$definitions = new Definitions(eagerAssertions: false);
```

The default is `true`. It cannot enable assertions disabled by PHP. Setting it
to `false` skips registration checks for class existence, compatibility and
canonical spelling. A misspelled class id can become a separate entry, so
some skipped diagnostics may never surface. Keep the default in composition
tests and run them with `zend.assertions=1`.

Duplicate registrations, invalid parameter keys, alias cycles and merge
conflicts still fail. Runtime checks are unchanged. Operations that require
reflection, including `parametersFromEnv()`, can still load classes.

Each builder keeps its own policy. A merge imports registrations without
replaying assertions. Later registrations use the receiving builder's policy.

## Testing the Composition

There is no ahead-of-time graph audit. Kaly resolves only what is actually used,
so the composition is validated by exercising it: build each real configuration
and resolve its real entry points.

```php
public function testWebApplicationComposition(): void
{
    $container = webDefinitions()->createContainer();
    $container->get(HttpKernel::class);
}

public function testWorkerComposition(): void
{
    $container = workerDefinitions()->createContainer();
    $container->get(Worker::class);
}
```

This covers the compositions and entry points actually exercised. A factory with
a runtime-dependent branch, or a dynamically computed id, can still introduce a
path your tests did not take; the goal is to cover real configurations, not to
prove the whole graph.

## The Container Is Not Registered By Default

No identifier is reserved and the container does not register itself. In
particular, `Psr\Container\ContainerInterface` is not automatically available:

```php
$container->has(ContainerInterface::class); // false
$container->get(ContainerInterface::class); // ReferenceNotFoundException
```

If you want an entry for it (or for any container), declare it explicitly — it
then behaves like any other service:

```php
$definitions->instance(ContainerInterface::class, $someContainer);
```

Factories and callbacks receive the container as an argument; they never need it
as an autowired dependency. The resolver does provide the current container to a
constructor or callable parameter typed exactly `Psr\Container\ContainerInterface`,
but that is a resolution capability, not an entry — see the
[architecture notes](./architecture.md).

`Definitions::has()` reports explicit service definitions and aliases;
`parameter()` and `callback()` do not create a definition.
[`Container::has()`](./architecture.md#has-reports-known-or-instantiable-entries)
reports runtime availability, including conventions and autowirable classes,
and follows an alias to its target. It does not guarantee that `get()` succeeds.

## Shared vs Fresh

`Definitions` configures what `Container::get()` returns. `get()` always returns
a shared service for the same id. Use the independent `Injector` when a fresh
concrete instance is required; see [Injector](./injector.md).

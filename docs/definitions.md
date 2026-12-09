# Definitions

The `Definitions` object is where you configure your dependency injection container.
It provides a fluent API for mapping identifiers to classes, objects, or closures,
and for declaring constructor parameters and post-construction callbacks.

```php
use Kaly\Di\Definitions;

$definitions = Definitions::create()
    ->set(\PDO::class, fn () => new \PDO('sqlite::memory:'))
    ->bind(LoggerInterface::class, FileLogger::class, ['path' => '/var/log/app.log'])
    ->callback(FileLogger::class, fn (FileLogger $logger) => $logger->open());
```

You can also build definitions from an array of `id => class|object|closure`:

```php
$definitions = Definitions::create([
    \PDO::class => fn () => new \PDO('sqlite::memory:'),
    LoggerInterface::class => FileLogger::class,
]);
```

## Setting Services

The identifier is usually a class or interface name, but it can be any unique string.

```php
$definitions
    ->set(\PDO::class, new \PDO('sqlite::memory:')) // an object instance
    ->set('app.cache', MyCache::class);             // a class name (auto-wired)
```

A closure is a lazy factory: it is executed the first time the id is requested by
`get()`, and its result is then shared. The closure receives the container as
its **only** argument: factory parameters are never autowired, so
`fn (App $app)` fails — declare the parameter as the container and fetch
services explicitly.

Type the parameter as `Kaly\Di\Container` when you fetch services from it:
that is the actual argument, and its `get()` is generic-typed, so
`$c->get(App::class)` keeps the type of `App`. The PSR
`ContainerInterface` also works (the closure then accepts a wider type), but
its `get()` returns `mixed`, which loses that typing.

```php
use Kaly\Di\Container;

$definitions->set(LoggerInterface::class, function (Container $c) {
    return new FileLogger($c->get(Config::class));
});
```

When a factory needs application state rather than a service it builds,
register that state in the container once and fetch it from the factory —
for instance Kaly's `App`, registered by the application itself:

```php
// $definitions->set(App::class, $app); // at the composition root

$definitions->set(RendererInterface::class, static fn (Container $c) => new TemplateRenderer(
    debug: $c->get(App::class)->isDebug(),
));
```

> `null` is not a valid definition. Concrete classes are already auto-wired, so a
> `null` entry would add nothing.

A service id can only be defined once. Setting or binding an id that is already
defined throws a `LogicException`; use `rebind()` to replace it intentionally
(see [Replacing a Definition](#replacing-a-definition)).

## Binding Abstractions

Use `bind($abstract, $concrete)` to map an interface or an abstract class to a
concrete implementation.

```php
$definitions->bind(UserRepositoryInterface::class, SqlUserRepository::class);
$definitions->bind(AbstractHandler::class, LoggingHandler::class);
```

The optional third argument is an array of named constructor arguments for the
abstract service id. Each value follows the same rules as
[`parameters()`](#setting-parameters).

The concrete class must be compatible with the abstraction. Configuration stays
explicit: there is no "single interface" auto-detection.

`bind()` means **"when `$abstract` is requested, build `$concrete` for this id"**. It
does not mean "`$abstract` is an alias of the `$concrete` entry". The two ids are
resolved and cached independently:

```php
$definitions->bind(FooInterface::class, Foo::class);

$a = $container->get(FooInterface::class);
$b = $container->get(Foo::class);

$a === $b; // false: two distinct shared instances
```

When you actually want an alias, use `alias()`:

```php
$definitions
    ->set(Foo::class, Foo::class)
    ->alias(FooInterface::class, Foo::class);

$container->get(FooInterface::class) === $container->get(Foo::class); // true
```

`get(alias)` delegates to `get(target)`: the target is built and configured
exactly once. The target must already be defined (a value or another alias).
Aliases cannot carry their own parameters or callbacks, and alias cycles are
rejected.

> A factory that returns another entry still works, but it is **not** an alias:
> the returned object is configured again for the alias id, so its callbacks run a
> second time. Use `alias()` when you want a true alias.

### `bind()` vs `alias()`

In short: `bind()` **chooses an implementation**, `alias()` **shares an identity**.

|                                        | `bind(Interface, Concrete)`                          | `alias(Interface, Concrete)`            |
| -------------------------------------- | ---------------------------------------------------- | --------------------------------------- |
| Resolution                             | Builds `Concrete` for the `Interface` id             | Delegates to `get(Concrete)`            |
| Identity                               | Distinct instance                                    | Same instance                           |
| Definition (factory) set on `Concrete` | Ignored                                              | Used                                    |
| Parameters                             | Those of `Concrete`, overridable for `Interface`     | Those of the target only                |
| Callbacks                              | Run for the `Interface` entry                        | Those of the target, run once           |

Both are useful. `bind()` lets two interfaces share an implementation class
with independent instances and configurations; `alias()` expresses that they
are the very same service.

#### Pitfall: a factory on the concrete class is not used by `bind()`

`bind()` only maps an id to a class name. It never looks up the definition of
that class, so a factory registered for the concrete class is **not** used:

```php
$definitions
    ->set(DatabaseTaskDispatcher::class, fn (ContainerInterface $c) => new DatabaseTaskDispatcher(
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
    ->set(DatabaseTaskDispatcher::class, fn (ContainerInterface $c) => new DatabaseTaskDispatcher(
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

When the values follow an environment naming convention, derive them instead
of listing them: `parametersFromEnv()` maps the constructor parameters to
`PREFIX_PARAMETER_NAME` variables and validates the conversions. See
[Configuration](./configuration.md#derive-parameters-from-the-environment).

```php
$definitions->parametersFromEnv(MyClass::class, 'APP');
```

When an id is bound to a class, parameters can be declared for either the id or the
concrete class. The id takes precedence. Pass the named values directly to
`bind()` when they belong to that binding. A later `parameters()` or
`parameter()` call for the same id can add or replace values.

A configured value always wins, `null` included. This is how to keep an optional
dependency such as `?Logger $logger = null` empty: without configuration it is
autowired when possible (see
[Nullable and optional dependencies](./architecture.md#nullable-and-optional-dependencies)).

Every configured parameter name must match a constructor parameter of the class
being built. A name that does not exist is a configuration error: it throws a
`DefinitionException` at resolution time (before any parameter closure runs),
instead of being silently ignored. The message lists the unknown names and the
available ones.

### Referencing Container Services

To pass a service from the container as a parameter, use a closure that receives the
container:

```php
$definitions->parameter(
    MyClass::class,
    'db',
    fn (ContainerInterface $c) => $c->get('db.connection'),
);
```

The closure is resolved lazily when the object is instantiated, so it always sees the
current state of the container.

Because a configured `Closure` is always executed, a constructor that expects a
closure itself (`__construct(\Closure $handler)`) must receive it wrapped in another
closure:

```php
$handler = fn (Request $r): Response => new Response();
$definitions->parameter(Router::class, 'handler', fn () => $handler);
```

### Resolution Errors

When a required parameter cannot be resolved, the message names the **immediate**
parameter of the object being built (not the deepest one), and the full chain is
available structurally:

```text
Unable to create object `App\Root`, cannot resolve parameter: `middle`
Path: App\Root::$middle -> App\Middle::$leaf -> App\Leaf::$apiKey
```

`UnresolvableParameterException` exposes `getObjectId()`, `getParameterName()` and
`getResolutionPath()`; the path is built from the cause chain, never parsed from
messages. Only the outermost exception carries the complete path, inner ones carry
their own suffix.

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

If multiple callbacks apply, they are executed in a deterministic order: interfaces
(alphabetically), then parents (top to bottom), then the concrete class, and finally
id-specific callbacks.

A callback receives the instance, then the container:

```php
$definitions->callback(MyService::class, function (MyService $service, ContainerInterface $c) {
    $service->setup($c->get(Config::class));
});
```

## Merging and Locking

### Merging

You can split your definitions across multiple files and merge them. Merging is
**additive**: service definitions are never implicitly replaced. Merging two
definitions that declare the same service id fails with a `DefinitionException`,
even when both declare the exact same value: two modules that both declare a
service own the same decision.

```php
$definitions1 = Definitions::create()->set('repository', UserRepository::class);
$definitions2 = Definitions::create()->set('mailer', Mailer::class);
$definitions1->merge($definitions2); // ok: disjoint ids
```

The check runs before anything is merged, so a failed `merge()` leaves the target
definitions completely unchanged (services, parameters and callbacks alike).
Conventions merge the same way: an identical source template on both sides is a
conflict, while distinct (even overlapping) templates coexist.

Parameters and callbacks keep their existing merge semantics (later values win
per key): they customize a definition rather than choosing which implementation
owns a service.

### Replacing a Definition

`rebind()` is the only operation that deliberately replaces an existing service
definition. It requires the id to already be defined.

```php
$definitions = applicationDefinitions();

// For a test, a demo, or a separate runtime: start from the real graph and
// intentionally swap one service.
$definitions->rebind(MailerInterface::class, FakeMailer::class);
```

`rebind()` accepts the same values as `set()` (class name, object, closure). When
the id names a class or an interface, the value is checked for compatibility whenever it is knowable without running user code: a class name or
a concrete object must be compatible, while a closure stays free because its
result is only known at execution time.

```php
$definitions->rebind(MailerInterface::class, FakeMailer::class);       // class name
$definitions->rebind(ClockInterface::class, new FrozenClock($now));    // object
$definitions->rebind(HttpClientInterface::class, fn (ContainerInterface $c) => new FakeHttpClient()); // closure
```

Rebinding an id that does not exist is an error, not a new definition: use
`set()` or `bind()` for that.

#### Resetting a Service’s Configuration

By default, `rebind()` keeps the constructor parameters and callbacks registered
for the service id. Use `resetConfiguration: true` when the replacement needs
different configuration:

```php
$definitions
    ->rebind(
        MailerInterface::class,
        FakeMailer::class,
        expected: SmtpMailer::class,
        resetConfiguration: true,
    )
    ->parameters(MailerInterface::class, messages: []);
```

The reset clears the constructor parameters and callbacks registered under
`MailerInterface::class`. Configuration under other ids still applies according
to the usual constructor parameter and callback lookup rules. If the
`expected:` guard rejects the replacement, the definition and its configuration
remain intact.

#### Guarding a Replacement

`rebind()` accepts an optional `expected` precondition. It then behaves as a
compare-and-swap: the replacement only happens when the id is still defined
*exactly* as the caller assumed.

```php
$definitions->rebind(
    StorageInterface::class,
    InMemoryStorage::class,
    expected: DatabaseStorage::class,
);
```

If the composition changed in the meantime, the call fails instead of silently
building on a stale assumption:

```text
Cannot rebind `StorageInterface`: expected `DatabaseStorage`, currently defined as `CachedStorage`.
```

The comparison is strict identity (`!==`), never structural equality: a
class-string is compared by value, and an object or a closure must be the very
same instance. This is what makes the guard useful for a test, a demo, a mock, a
CLI variant, or a package adapting a known composition: when the main
configuration evolves, the override fails immediately instead of carrying an
outdated hypothesis indefinitely. When the main implementation legitimately
changes, the override is expected to break and be updated.

Use the named `expected:` argument so the intent stays obvious at the call site.

> `rebind()` changes the service for the whole container. It is intended for an
> alternate composition, such as a test or a separate runtime. For one consumer
> that needs a different dependency **inside the same container**, configure that
> consumer explicitly instead:
>
> ```php
> $definitions->parameter(
>     MyService::class,
>     'mailer',
>     fn (ContainerInterface $c) => $c->get(FakeMailer::class),
> );
> ```

### Locking

Once a `Definitions` object is locked, it cannot be modified. This prevents runtime
changes to the container configuration. Any mutator (`set()`, `bind()`,
`bindConvention()`, `rebind()`, `parameter()`, `parameters()`, `callback()`,
`merge()`) then throws a `DefinitionException`.

Locking is enforced at runtime, whether or not assertions are enabled, so the
guarantee holds in production too.

```php
$definitions->lock();
```

Locking happens automatically at the composition root: `createContainer()` locks
before creating the container, and the `Container` constructor locks the
definitions it receives (`lock()` is idempotent). Mutations must therefore stop
before the first container is built from a `Definitions` object:

```php
$definitions = Definitions::create()->set(Foo::class, new Foo());
$container = new Container($definitions);

$definitions->set(Bar::class, new Bar()); // DefinitionException: locked
```

### Creating the Container

`createContainer()` is the terminal method of the fluent chain. It locks the
definitions and creates the container:

```php
$container = Definitions::create()
    ->set(PDO::class, fn () => new PDO('sqlite::memory:'))
    ->createContainer();
```

## Configuration Errors and Assertions

Kaly DI puts each check where its cost is reasonable.

**Unconditional configuration invariants** always throw a `DefinitionException`,
whether or not assertions are enabled. They are already known and cheap to check,
and require no autoloading or reflection:

- mutating locked definitions,
- defining the same id twice with `set()` or `bind()`,
- a `merge()` collision,
- rebinding an unknown id,
- a `rebind()` `expected` precondition mismatch,
- a factory returning something other than an object or a class-string (once it has
  been executed).

```php
$definitions->bind(FooInterface::class, Foo::class);
$definitions->bind(FooInterface::class, OtherFoo::class);
// DefinitionException: Service `FooInterface` is already defined.
```

**Checks that may autoload or reflect code the runtime might never use** (class
existence, binding compatibility, argument types) use PHP `assert()`. They give
immediate feedback in development (`zend.assertions = 1`) and are disabled in
production (`zend.assertions = -1`), so production never visits services it does
not use.

`DefinitionException` extends `LogicException` and also implements the PSR-11
`ContainerExceptionInterface`, because it can surface from `Container::get()` — for
instance when a factory returns an illegal value.

## Testing the Composition

There is no ahead-of-time graph audit. Kaly resolves only what is actually used, so
the composition is validated by exercising it: build each real configuration and
resolve its real entry points.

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

This covers the compositions and entry points actually exercised. A factory with a
runtime-dependent branch, or a dynamically computed id, can still introduce a path
your tests did not take; the goal is to cover real configurations, not to prove the
whole graph.

## The Container Is Not Registered By Default

No identifier is reserved and the container does not register itself, with one
deliberate exception: `stdClass` cannot be used as a service id or an alias in any
spelling. It names PHP's generic anonymous object, so such an entry could not be
distinguished from an arbitrary object value.

In particular, `Psr\Container\ContainerInterface` is not automatically available:

```php
$container->has(ContainerInterface::class); // false
$container->get(ContainerInterface::class); // ReferenceNotFoundException
```

If you want an entry for it (or for any container), declare it explicitly — it then
behaves like any other service:

```php
$definitions->set(ContainerInterface::class, $someContainer);
```

Factories and callbacks receive the container as an argument; they never need it as
an autowired dependency. The resolver does provide the current container to a
constructor or callable parameter typed exactly `Psr\Container\ContainerInterface`,
but that is a resolution capability, not an entry — see the
[architecture notes](./architecture.md).

Note that `parameter()` and `callback()` do not create a definition: `has()` only
reports entries registered with `set()` (or `bind()`).

## Shared vs Fresh

`Definitions` configures what `Container::get()` returns. `get()` always returns a
shared instance. For a fresh instance, see the [Injector](./injector.md).

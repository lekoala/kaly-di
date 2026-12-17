# Upgrade guide

## 0.8.0

### Per-builder eager registration assertions

`new Definitions()` and `Definitions::create()` now accept an optional
`eagerAssertions` flag. Valid configurations need no migration: the default
`true` preserves the existing registration checks.

Because the first argument is now that boolean flag, legacy definition arrays
fail with a native `TypeError` instead of the 0.7.x `DefinitionException`
migration message. They remain removed: use `bind()`, `instance()`, `factory()`
and `alias()` explicitly.

## 0.7.0

This release removes several ambiguous forms before the public API is frozen.

### Explicit service registration replaces `set()`

`set()` and definition arrays passed to `Definitions::create()` or
`new Definitions()` are removed. Choose the registration operation explicitly:

```php
// Before
$di->set(Foo::class, Foo::class);
$di->set(Foo::class, new Foo());
$di->set(Foo::class, fn (Container $c) => new Foo($c->get(Bar::class)));

// After
$di->bind(Foo::class, Foo::class);                    // independent construction
$di->instance(Foo::class, new Foo());                 // existing object
$di->factory(Foo::class, fn (Container $c) => new Foo($c->get(Bar::class)));
```

For an interface, `bind()` remains the normal construction mapping. Use
`alias()` when two ids must share the same service identity. Alias targets may
now be explicit definitions, other aliases, autowirable concrete classes,
convention-backed services, or definitions registered later.

PHP silently ignores extra positional arguments passed to user-defined methods.
In 0.7.x, obsolete calls such as `new Definitions($entries)` and
`Definitions::create($entries)` throw an explicit migration error instead of
producing an empty builder; since 0.8.0 they raise the native `TypeError`
described above. Removed positional `rebind()` options
are rejected explicitly for the same reason.

### `Literal` marks closure-valued constructor parameters

Configured closures keep their historical lazy behavior: they are evaluated
with the container when the consuming object is built. No migration is needed
for container-aware parameters.

When a constructor must receive the closure itself, mark that exceptional case
explicitly:

```php
use Kaly\Di\Literal;

$di->parameter(Router::class, 'handler', new Literal($handler));
```

This applies consistently to `parameter()`, `parameters()`, `defaults()` and
parameter arrays passed to `bind()`. The independent `Injector` never performs
container closure evaluation.

### Factories must return objects

A factory returning a class-string is no longer resolved implicitly. Return the
object, or express a class construction with `bind()`:

```php
// Before
$di->set('worker', fn () => Worker::class);

// After
$di->bind('worker', Worker::class);
// or
$di->factory('worker', fn () => new Worker());
```

### `rebind()` is intentionally smaller

`rebind()` now has the shape `rebind(string $id, string|object $implementation)`.
It requires an existing definition and preserves parameters and callbacks.
The `expected` and `resetConfiguration` options are removed; express those
conditions directly in PHP when a composition needs them.

A class-string means an independent construction and an object means a service
instance. A closure is an object, so it is the replacement service itself — not
a factory. Replace with a factory explicitly:

```php
$di
    ->remove(HttpClientInterface::class)
    ->factory(HttpClientInterface::class, fn () => new FakeHttpClient());
```

`remove()` deletes the definition or alias plus the parameters and callbacks
owned by that exact id. It throws a `DefinitionException` when the id has no
definition, alias, parameters or callbacks; an empty `defaults($id)` registers
nothing, so it does not make a later `remove($id)` valid.

### Containers snapshot configuration instead of locking it

`lock()` and `isLocked()` are removed. A `Definitions` object can be adjusted
after creating a container, and each new container receives the configuration
snapshot as it exists at that point:

```php
$production = $di->createContainer();

$di->rebind(ClockInterface::class, new FrozenClock($now));
$testing = $di->createContainer();
```

Configuration arrays are isolated by PHP copy-on-write. Objects registered
with `instance()` remain shared across containers.

### Composition is stricter

`merge()` is atomic and now also rejects identical parameter names, identical
callback keys and duplicate convention source templates — even when the values
are identical. Complementary parameters and distinct callbacks can still come
from different modules.

Use the new `defaults()` operation to complete missing parameters without
replacing explicit values, including explicit `null`:

```php
$di->defaults(Mailer::class, port: 587, timeout: 30);
```

### Smaller API adjustments

- `Injector::make(string $__class, mixed ...$arguments): object` and
  `Injector::invoke(callable $__callable, mixed ...$arguments): mixed` use
  technically prefixed fixed parameters. Calls using `class:` or `callable:`
  for the method's own technical parameter must be adjusted, but ordinary
  target parameters with those names now work naturally.
- `Reflection::getParameterTypeName()` is replaced by
  `getParameterClassName()` and `getParameterClassNames()`, so unions with
  several object candidates do not hide their ambiguity. Existing
  `getParameterClass()` adopts the same rule and returns null for such unions
  instead of selecting the first object candidate. A DNF branch containing an
  intersection is ambiguous too, even when the union has only one named object
  branch.
- `parameters()` and `defaults()` are named-argument APIs.
  Positional values are rejected explicitly instead of being normalized into
  parameter names that cannot match a constructor.
- `stdClass` has no special prohibition. Like every internal PHP class it is
  never autowired, but it can be registered explicitly as an instance.
- `Definitions::get()`, `getAliases()` and bulk raw-array accessors are
  replaced by `serviceIds()` and the explicit readers `definitionFor()`, `aliasFor()`,
  `parametersFor()` and `callbacksFor()`.

## After 0.5

Remove the provenance argument from `set()`, `bind()`, `bindConvention()` and
`rebind()`, including calls using `source:`. Remove reads of `sourceFor()`.
Kaly already reports module ownership at composition time. If a standalone
application needs ownership labels, track them where it assembles definitions.
The container's conflict diagnostics still identify the conflicting service ids
or convention templates.

```php
// Before
$di->bind(StorageInterface::class, DatabaseStorage::class, 'core');

// After
$di->bind(StorageInterface::class, DatabaseStorage::class);

// With constructor arguments for this binding
$di->bind(StorageInterface::class, DatabaseStorage::class, [
    'table' => 'documents',
]);
```

# Kaly DI

[![Latest Version](https://img.shields.io/packagist/v/lekoala/kaly-di)](https://packagist.org/packages/lekoala/kaly-di) [![Total Downloads](https://img.shields.io/packagist/dt/lekoala/kaly-di)](https://packagist.org/packages/lekoala/kaly-di) [![License](https://img.shields.io/packagist/l/lekoala/kaly-di)](https://packagist.org/packages/lekoala/kaly-di) [![PHP Version Require](https://img.shields.io/packagist/php-v/lekoala/kaly-di)](https://packagist.org/packages/lekoala/kaly-di)

> Small PSR-11 autowiring container for PHP 8.3+

Kaly DI is a lightweight dependency injection container built around a strict
separation of concerns:

- **`Definitions`** — Kaly-specific configuration, used at the composition root.
- **`Container`** — a PSR-11 container. At runtime, the only API is `get()`/`has()`.
- **`Injector`** — an independent utility for building fresh instances and invoking callables.

Application code should normally receive its dependencies directly rather than the
container itself.

## Key Features

- **PSR-11 Compliance:** interoperable with PHP standards.
- **No Attributes, No Magic:** plain PHP configuration, no attributes or compilation.
- **Strongly Typed Definitions:** define dependencies in PHP for full IDE support.
- **Conventions, then explicit composition:** `bindConvention()` derives implementations, `parametersFromEnv()` derives scalar configuration; `bind()` and `parameters()` express every exception.
- **Fail-fast composition:** duplicate service definitions are rejected; intentional overrides use `rebind()`.
- **Lazy configured closures:** constructor-parameter closures are evaluated against the container; `Literal` marks the rare closure-valued parameter.
- **Independent containers:** each container owns a configuration snapshot and its own service cache.
- **Predictable errors:** configuration invariants throw `DefinitionException`; development-only checks use `assert()`.
- **Autowiring:** concrete user classes are resolved automatically; bind interfaces when needed. Internal PHP classes (`PDO`, `DateTimeImmutable`...) are never autowired: define them.
- **Predictable `has()`:** true for explicit definitions/bindings or instantiable concrete classes; constructor resolution may still fail in `get()`.
- **Explicit Lifecycle:** `Container::get()` returns shared services, `Injector::make()` instantiates fresh concrete classes.
- **Developer Friendly:** typed error reporting and development-only assertions.

## Installation

```bash
composer require lekoala/kaly-di
```

## Quick Start

```php
use Kaly\Di\Container;
use Kaly\Di\Definitions;
use Kaly\Di\Injector;

// 1. Configure the graph at the composition root
$definitions = Definitions::create()
    ->factory(\PDO::class, fn () => new \PDO('sqlite::memory:'))
    ->bind(LoggerInterface::class, FileLogger::class);

// 2. Create the container
$container = new Container($definitions);

// 3. Resolve services (shared)
$pdo = $container->get(\PDO::class);
$logger = $container->get(LoggerInterface::class);

// 4. Build fresh instances with the Injector
$injector = new Injector($container);
$fresh = $injector->make(MyService::class);
```

## `get()` resolves services, `make()` instantiates classes

```php
$container->get(Foo::class);   // shared instance, configured by Definitions
$injector->make(Foo::class);   // fresh concrete instance, independent of Definitions
```
- `Container::get()` resolves configured container entries (definitions, bindings, objects, factories). Entries are shared: two calls with the same id return the same object.
- `Injector::make()` instantiates a concrete class independently of container definitions. It uses PSR-11 only to resolve the object dependencies of that class. An interface or abstract class cannot be built with `make()`.

## Resolution order

1. **Explicit configuration** — `bind()`, `instance()`, `factory()`, `parameters()`, `alias()`.
2. **Conventions** — `bindConvention()` for implementations, `parametersFromEnv()` for values.
3. **Autowiring** — a concrete class resolves its object dependencies by type.
4. **Fail explicitly** — an ambiguous or missing dependency is an error, never a guess.

> **Conventions over annotations, explicit configuration over magic.**

| Primitive | Question it answers |
| --- | --- |
| `bind()` | Which implementation? |
| `bindConvention()` | Which implementation, by rule? |
| `parameters()` | Which values? |
| `parametersFromEnv()` | Which values, by rule? |

## Autowire objects; configure values

Object dependencies are resolved by type. Scalar configuration is provided
explicitly at the composition root:

```php
$definitions = Definitions::create()
    ->bind(LoggerInterface::class, FileLogger::class, ['path' => '/var/log/app.log'])
    ->parameters(LogWriter::class, path: '/var/log/app.log', retries: 3);

$container = new Container($definitions);
$logger = $container->get(LoggerInterface::class);
$writer = $container->get(LogWriter::class);
```

Values that follow a naming convention can be derived instead of listed:

```php
$definitions = Definitions::create()
    ->bind(LoggerInterface::class, FileLogger::class, ['path' => '/var/log/app.log'])
    ->parametersFromEnv(StripeConfig::class, 'STRIPE');

// STRIPE_SECRET_KEY, STRIPE_API_URL, STRIPE_TIMEOUT... fill the constructor.
// Absent variables are omitted, so constructor defaults still apply.
```

Explicit configuration stays available for every exception:

```php
$definitions
    ->parametersFromEnv(StripeConfig::class, 'STRIPE')
    ->parameter(StripeConfig::class, 'secretKey', $vaultKey);
```

The environment is read at composition, never during resolution. See
[**Configuration**](./docs/configuration.md) for the full contract.

> [!WARNING]
> Autowiring lets `get()` and `make()` instantiate any loadable concrete class.
> Never pass an id coming from user input (a route segment, a query parameter...)
> to `get()`/`make()`: map it to an allowed list of classes first.

## Documentation

Detailed guides are available in the `docs/` directory:

- [**Definitions**](./docs/definitions.md): bindings, parameters, callbacks and merging.
- [**Injector**](./docs/injector.md): building fresh instances and invoking callables.
- [**Configuration**](./docs/configuration.md): environment conventions, strict conversions and manual escape hatches.
- [**Async**](./docs/async.md): synchronous resolution, shared services and long-lived processes.
- [**Architecture**](./docs/architecture.md): design decisions and the PSR-11 boundary.
- [**Versioning**](./docs/versioning.md): the promised API, `@internal` plumbing and support policy.
- [**Kaly Mago**](https://github.com/lekoala/kaly-mago): optional Mago analysis for explicit literal `bind()` declarations.

Recipes for common application needs:

- [**Injecting Collections**](./docs/recipes/collections.md): lists and named collections of services with plain parameter factories — no tags, no collection API.
- [**Using Symfony Components**](./docs/recipes/symfony-components.md): Console, EventDispatcher and Twig composed with Kaly DI, from explicit registration to optional build-time discovery.

## Reflection Helpers

Pure, dependency-free utilities live in `Kaly\Di\Reflection`:

```php
use Kaly\Di\Reflection;

Reflection::tryClass($name); // ?ReflectionClass, cached, never caches misses
Reflection::getShortClassName($object); // e.g. "MyService"
Reflection::getClassNamespace(MyService::class); // e.g. "App\Service"
Reflection::getParameterTypes($reflectionParameter); // named/intersection types
Reflection::getParameterScalarType($reflectionParameter); // ?ReflectionNamedType
Reflection::getParameterClassName($reflectionParameter); // ?class-string, null when ambiguous
Reflection::getParameterClassNames($reflectionParameter); // list<class-string>
Reflection::getParameterClass($reflectionParameter); // ?ReflectionClass
```

`tryClass()` returns `null` for a missing class, an interface or a trait. It shares
the container's reflection cache: one entry per class whatever the spelling, and
failed lookups are never cached, so it is safe for names built from a request (a
controller resolved from a route). Autoloader exceptions propagate.

`getParameterTypes()` only inspects the declared type: a union contributes its
members, while a single named or intersection type contributes itself.
`getParameterScalarType()` recognizes `string`, `int`, `float` and `bool`,
including their nullable forms; complex unions, intersections, literal boolean
types (`true` and `false`) and non-scalar types return `null`. Nullability stays
on the returned `ReflectionNamedType` (`allowsNull()`).

Parameter resolution (`Parameters::resolveParameters()`)
is the internal engine of `Container`/`Injector` and is deliberately not part
of the public API: unlike the legacy permissive resolver, it never invents
`''/0/false/[]` defaults and throws `UnresolvableParameterException` for
required parameters that cannot be satisfied. `resolveParameters()` returns
the final positional list ready for a Reflection call (variadic spread
included). Argument lists themselves are validated first: unknown named
arguments, double assignments, surplus positionals and positional-after-named
are rejected with an `InvalidArgumentException` before anything is resolved.
When a union parameter has several available candidates, resolution fails with
an `UnresolvableParameterException` naming them instead of picking one: pass the
dependency explicitly.

## Configuration Errors, Assertions and Composition Tests

Kaly DI puts each check where its cost is reasonable:

- **Unconditional configuration invariants** always throw a `DefinitionException`,
  whether or not assertions are enabled: defining the same id twice,
  a `merge()` collision, rebinding or removing an unknown id, or a factory
  returning an illegal value once it has run.
  These facts are already known and cheap to check.
- **Invalid arguments and unsupported signatures** are rejected regardless of
  assertion settings. `Injector` throws an `InvalidArgumentException` before
  resolving dependencies. `Container::get()` rejects unknown configured parameter
  names with a `DefinitionException` before evaluating configured closures. Type mismatches and by-reference parameters are checked after those
  closures run and surface as a `ContainerException` wrapping the
  `InvalidArgumentException`.
- **Checks that may autoload or reflect code the runtime might never use** (class
  existence, binding compatibility) use PHP `assert()`. They run in
  development (`zend.assertions = 1`) and are disabled in production
  (`zend.assertions = -1`). Use `Definitions::create(eagerAssertions: false)`
  to [skip registration assertions](docs/definitions.md#eager-registration-assertions)
  for one builder while keeping application assertions enabled.
- **The composition is validated by its tests.** There is no ahead-of-time graph
  audit: Kaly resolves only what is actually used. Build each real configuration and
  resolve its real entry points instead:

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

`DefinitionException` extends `LogicException` and also implements the PSR-11
`ContainerExceptionInterface`, because it can surface from `Container::get()` — for
instance when a factory returns a non-object.

## Examples and Testing

Prefer meaningful intermediate variables and explicit alternatives over shorter code
that hides intent. Treat lint metrics as prompts for review, not targets for decomposition.

Check the [unit tests](./tests) for comprehensive usage examples covering all features.

Run mutation testing with [Infection](https://infection.github.io/guide/) to check
whether the tests detect changes to the source code:

```bash
composer install
composer infection
```

Use PHP 8.4+ for PHPUnit 12 and a working coverage driver (Xdebug, PCOV or
phpdbg). With Xdebug, set `XDEBUG_MODE=coverage` in your shell. Assertions are
enabled by the Composer script, just as for `composer phpunit`. Infection runs
the initial suite in random order before testing mutations of `src`.
Reports are written to `var/infection.html`, `var/infection.log` and
`var/infection-summary.txt`.

To reuse PHPUnit coverage, generate XML coverage and a JUnit report first:

```bash
composer phpunit -- --coverage-xml=var/coverage/coverage-xml --log-junit=var/coverage/junit.xml
composer infection -- --coverage=var/coverage
```

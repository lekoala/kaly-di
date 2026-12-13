# Configuration values, environment and migration

Kaly DI has no equivalent of Symfony's `#[Autowire]` attribute or `%env(...)%`
expression language. The container resolves **object dependencies by type**.
Configuration values (strings, integers, booleans) are resolved once at the
**composition root** and passed explicitly as constructor parameters.

> **Autowire objects; configure values.**

The separation is:

```text
environment / .env
        ↓
application boot
        ↓
typed PHP values
        ↓
Definitions
        ↓
application services
```

Application services never need to know whether a value came from an
environment variable, a PHP default, a config file or a test override.

There are three levels of composition:

1. **Autowiring** — object dependencies follow PHP types.
2. **Conventions** — `bindConvention()` derives implementations and
   `parametersFromEnv()` derives scalar values from environment variables.
3. **Explicit composition** — `bind()`, `instance()`, `factory()`, `alias()`, `parameters()` and
   `callback()` express application decisions, including every exception to a
   convention.

## From attributes to explicit parameters

A service using framework metadata may look like this:

```php
final readonly class NotificationComposer
{
    public function __construct(
        private TemplateEngineInterface $templates,
        private TranslatorInterface $translator,
        #[Autowire('%env(NOTIFICATION_FROM)%')]
        private string $from,
        #[Autowire('%kernel.default_locale%')]
        private string $defaultLocale,
    ) {}
}
```

With Kaly DI, remove the configuration metadata from the service:

```php
final readonly class NotificationComposer
{
    public function __construct(
        private TemplateEngineInterface $templates,
        private TranslatorInterface $translator,
        private string $from,
        private string $defaultLocale,
    ) {}
}
```

`TemplateEngineInterface` and `TranslatorInterface` are normal object
dependencies: autowired or explicitly bound. The two scalars are configured
at the composition root:

```php
use Kaly\Di\Definitions;

$requiredEnv = static function (string $name): string {
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException("Required environment variable {$name} is missing.");
    }

    return $value;
};

$definitions = Definitions::create()
    ->bind(TranslatorInterface::class, Translator::class)
    ->bind(TemplateEngineInterface::class, NativeTemplateEngine::class)
    ->parameters(
        NotificationComposer::class,
        from: $requiredEnv('NOTIFICATION_FROM'),
        defaultLocale: getenv('APP_DEFAULT_LOCALE') ?: AppDefaults::DEFAULT_LOCALE,
    );
```

The dependency direction is inverted compared to attributes:

```text
Attributes
service class
    ↓
#[Autowire]
    ↓
container/env expression

Kaly DI
composition root
    ↓
resolved PHP value
    ↓
service constructor
```

The service is now ordinary PHP.

`Kaly\Util\Env` (separate optional utility, not a dependency of this library)
may replace the manual `getenv()` helpers above with typed readers such as
`Env::getString()`, `Env::getInt()` and `Env::getBool()`. It is a
convenience, not a requirement.

## Derive parameters from the environment

Scalar configuration that follows a naming convention does not need one
`parameters()` call per value. `parametersFromEnv()` derives the constructor
arguments from environment variables:

```php
$definitions = Definitions::create()
    ->bind(PaymentGateway::class, StripeGateway::class)
    ->parametersFromEnv(StripeGateway::class, 'STRIPE');
```

```text
STRIPE_SECRET_KEY          → $secretKey
STRIPE_API_URL             → $apiUrl
STRIPE_MAX_NETWORK_RETRIES → $maxNetworkRetries
STRIPE_VERIFY_SSL          → $verifySSL
```

The prefix is mandatory. Parameter names become `UPPER_SNAKE_CASE`: camelCase
boundaries, acronym runs and digits split into words (`XMLHttpRequest` becomes
`XML_HTTP_REQUEST`, `oauth2Token` becomes `OAUTH2_TOKEN`). Two parameters that
produce the same variable are an error, not a silent choice.

Only **present** variables are mapped; an absent one is simply omitted, so
constructor defaults and autowiring keep applying:

```php
final readonly class SearchConfig
{
    public function __construct(
        public string $url,
        public string $apiKey,
        public int $timeout = 30,
        public bool $debug = false,
    ) {}
}
```

```text
SEARCH_URL=https://search.example.com
SEARCH_API_KEY=my-key
# SEARCH_TIMEOUT and SEARCH_DEBUG are absent
```

gives `['url' => '...', 'apiKey' => 'my-key']`: `timeout` and `debug` keep
their PHP defaults.

### Conversions are strict

| Type | Accepted | Rejected |
| --- | --- | --- |
| `string` | the literal value, including `''` and `'null'` | — |
| `int` | canonical decimal, optional sign | leading zeros, decimals, exponents, whitespace, overflow |
| `float` | decimal or exponent notation, finite | `INF`, `NAN`, commas, whitespace |
| `bool` | `true`, `false`, `1`, `0` (case-insensitive) | `yes`, `no`, `on`, `off`, `''` |

A value that cannot be converted fails at composition with a
`DefinitionException` naming the **variable**, never echoing the value:

```text
Environment variable `CHATWOOT_ACCOUNT_ID` must be an integer.
```

Absent, empty and explicit null stay distinct: `''` is an empty string (and a
conversion error for `int`, `float` or `bool`), an explicit `null` is only
accepted for a nullable parameter, and `'null'` is a literal string.

### What the mapper owns

| Case | Behaviour |
| --- | --- |
| Object dependency | ignored, autowired normally |
| `array`, enum, complex union, `mixed`, untyped | ignored, configure explicitly |
| Variadic or by-reference parameter | ignored |
| Class without a constructor | empty mapping |
| Absent variable | parameter omitted |
| Present variable with an invalid value | `DefinitionException` |
| Colliding or non-convertible scalar name | `DefinitionException` |
| Invalid prefix, missing or non-instantiable class | `DefinitionException` |

A complete mapping is computed before anything is written to `Definitions`, so
an invalid third variable never leaves the first two registered.

### Source and timing

By default the process environment is read, with `$_ENV` taking precedence
over `getenv()`; an explicit array is the only source consulted:

```php
$definitions->parametersFromEnv(StripeGateway::class, 'STRIPE', $environment);
```

`EnvParameters::map()` returns the same named-argument array without touching
`Definitions`, for bindings, factories and standalone use:

```php
$definitions->bind(
    PaymentGateway::class,
    StripeGateway::class,
    EnvParameters::map(StripeGateway::class, 'STRIPE', $environment),
);
```

Mapping happens **during composition**, not during resolution: load the
`.env` first, then compose. A value read at boot is stable for the process
lifetime, including long-running workers. The container never reads the
environment itself.

### Exceptions stay explicit

A value that does not follow the convention is one `parameter()` call away:

```php
$definitions
    ->parametersFromEnv(StripeGateway::class, 'STRIPE')
    ->parameter(
        StripeGateway::class,
        'secretKey',
        $requiredEnv('STRIPE_SECRET'),
    );
```

For the same id, the last write wins; a binding's own constructor arguments
keep priority over class-level mapping. There is no per-parameter override map
and no `.env` generation: the mapper handles the regular part, explicit
configuration handles the rest.

> [!NOTE]
> `Kaly\Util\Env` is a different contract: `Env::getInt()` is permissive and
> `Env::get()` treats `''` and `'null'` as missing. `parametersFromEnv()` is
> strict and literal. Choose per call site; do not mix expectations.

## Where defaults belong

Distinguish an **application default** from a **deployment setting**.

A value that is part of normal application behaviour belongs in PHP:

```php
final class AppDefaults
{
    public const string DEFAULT_LOCALE = 'en';
}
```

The environment may override it:

```php
$locale = getenv('APP_DEFAULT_LOCALE');
$defaultLocale = is_string($locale) && $locale !== ''
    ? $locale
    : AppDefaults::DEFAULT_LOCALE;
```

Prefer this over committing a `.env` entry just to restate an application
decision. The effective rule is:

```text
PHP default
    ↑ overridden by
environment
```

A fresh checkout then behaves sensibly without requiring an environment
variable for every default.

`parametersFromEnv()` follows this rule: it never materialises a default, so
the constructor stays the owner of the default. If a deployment default
currently lives in a `getenv()` call, move it into the constructor (or keep
that value explicit) before adopting the mapper.

Values that genuinely depend on the deployment should have no fake default:

```php
$from = $requiredEnv('NOTIFICATION_FROM');
```

is better than inventing `notifications@example.com` when no universally
correct sender exists. Secrets follow the same rule: read them from the
deployment environment and fail fast when a required value is missing.

## Resolve environment values at boot

`parametersFromEnv()` is the recommended path for values that follow the
convention. The manual lookup below remains the escape hatch for irregular
names, computed values and non-scalar configuration.

Environment lookup belongs at the composition root, before the container is
created:

```php
$definitions->parameters(
    NotificationComposer::class,
    from: $requiredEnv('NOTIFICATION_FROM'),
);
```

Avoid lazy configuration unless delayed resolution is actually needed:

```php
// Avoid: hides environment I/O inside resolution
$definitions->parameter(
    NotificationComposer::class,
    'from',
    static fn () => getenv('NOTIFICATION_FROM'),
);
```

Resolving configuration at boot gives a stable composition:

```text
boot
  ├─ load environment
  ├─ apply PHP defaults
  ├─ validate required values
  ├─ convert types
  ├─ build Definitions
  └─ lock composition

requests
  └─ use already configured services
```

This matters especially for long-running workers and async runtimes:
configuration stays stable for the process lifetime and service resolution
performs no unexpected environment or external I/O. `kaly-di` never reads the
environment during resolution: `parametersFromEnv()` reads it at composition,
only when called.

## Prefer typed configuration objects when values form a concept

Direct constructor parameters fit one or two values:

```php
$definitions->parameters(
    NotificationComposer::class,
    from: $from,
    defaultLocale: $defaultLocale,
);
```

When several values belong together or are consumed by multiple services,
use a small typed configuration object:

```php
final readonly class NotificationConfig
{
    public function __construct(
        public string $from,
        public string $defaultLocale,
    ) {}
}
```

Build it once:

```php
$config = new NotificationConfig(
    from: $requiredEnv('NOTIFICATION_FROM'),
    defaultLocale: $defaultLocale,
);

$definitions->instance(NotificationConfig::class, $config);
```

The service then depends on the concept, not on primitives:

```php
final readonly class NotificationComposer
{
    public function __construct(
        private TemplateEngineInterface $templates,
        private TranslatorInterface $translator,
        private NotificationConfig $config,
    ) {}
}
```

This pays off once configuration has validation or several related fields,
and avoids repeating primitive wiring across consumers. Do not create a
generic `Config` bag just to avoid constructor parameters: prefer small
objects such as `NotificationConfig`, `DatabaseConfig` or `StorageConfig`.

## Mapping common patterns

| Before (attribute / parameter system) | Kaly DI                                     |
| ------------------------------------- | ------------------------------------------- |
| Type autowiring                       | Type autowiring                             |
| `#[Autowire('%env(FOO)%')]`           | `parametersFromEnv()` or `parameters()`     |
| `#[Autowire('%some.parameter%')]`     | PHP value + `parameters()`                  |
| Parameter file / `services.yaml`      | PHP constant / configuration at root        |
| `%env(int:PORT)%`                     | Strict `parametersFromEnv()` int conversion |
| `%env(bool:FEATURE)%`                 | Strict `parametersFromEnv()` bool conversion |
| Service binding                       | `Definitions::bind()`                       |
| Explicit object                       | `Definitions::instance()`                    |
| Custom construction                   | `Definitions::factory()`                     |
| Per-service scalar arguments          | `Definitions::parameters()`                 |
| Test service override                 | `Definitions::rebind()`                     |

The goal is not to recreate a parameter system inside Kaly DI. The goal is
to turn external configuration into normal typed PHP values **before** they
enter the dependency graph.

## Convert types with explicit rejection

`parametersFromEnv()` applies this rule for you. When you convert manually, a
bare `(int)` cast or `filter_var()` without a failure check silently turns an
invalid value into `0` or `false`. Validate at boot and reject what does not
parse, so a misconfigured deployment fails before any service is built. Never
echo the value: it may be a secret.

```php
$portRaw = $requiredEnv('PORT');
if (!ctype_digit($portRaw)) {
    throw new RuntimeException('PORT must be a positive integer.');
}
$port = (int) $portRaw;

$featureRaw = $requiredEnv('FEATURE_FLAG');
$feature = filter_var($featureRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
if ($feature === null) {
    throw new RuntimeException('FEATURE_FLAG must be a boolean value.');
}
```

## Complete example

Composition owns the configuration with explicit interface bindings:

```php
$definitions = Definitions::create()
    ->bind(TranslatorInterface::class, Translator::class)
    ->bind(TemplateEngineInterface::class, NativeTemplateEngine::class)
    ->parameters(
        NotificationComposer::class,
        from: $requiredEnv('NOTIFICATION_FROM'),
        defaultLocale: $defaultLocale,
    );

$container = $definitions->createContainer();
$composer = $container->get(NotificationComposer::class);
```

A test composes the same class differently without changing it:

```php
$definitions = Definitions::create()
    ->bind(TranslatorInterface::class, FakeTranslator::class)
    ->bind(TemplateEngineInterface::class, FakeTemplateEngine::class)
    ->parameters(
        NotificationComposer::class,
        from: 'test@example.test',
        defaultLocale: 'en',
    );
```

An existing composition is overridden with `rebind()`, which requires the id
to already be defined:

```php
$definitions->rebind(TranslatorInterface::class, FakeTranslator::class);
```

No environment mutation, attribute reflection or hidden parameter lookup is
involved.

## Rules to remember

- `parametersFromEnv()` maps during composition; the container never reads the
  environment. Absent variables are omitted, so constructor defaults apply.
- A prefix is mandatory. An explicit `parameter()` overrides a mapping for the
  same id, and a binding's own arguments override class-level mapping.
- Environment diagnostics name the variable, never its value.
- Each container owns the configuration snapshot as it existed when created;
  overrides for another container can happen on the builder afterwards.
- `rebind()` requires an existing definition: use `bind()`, `instance()` or
  `factory()` for new ids. It preserves parameters and callbacks. Use
  `remove()` first when replacement with a factory or a clean configuration is
  intentional.
- Pass binding-specific constructor arguments as a named array to `bind()`.
  Use `parameters()` for a concrete class or to update several arguments on an
  existing service id. Use `parameter()` to update one argument.
- Constructor parameters declared in `Definitions` apply to
  `Container::get()`. They are not applied to the root class built by
  `Injector::make()`; see [Injector](./injector.md). Object dependencies of
  that root still come from the container.

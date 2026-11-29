# Using Symfony Components

Kaly DI is independent of any framework, but it composes well with Symfony
components used as libraries — Console, EventDispatcher, Twig,
HttpFoundation — without Symfony's own DependencyInjection component, without
FrameworkBundle, and without any new container feature. This recipe is a
progressive composition strategy: each level is optional, and explicit
registration remains a perfectly valid final answer.

The key enabler is that these components expose **registries**, not
collection constructors: `Application` has a command loader, `EventDispatcher`
has `addSubscriber()`, Twig's `Environment` has `addExtension()`. Contribution
is a composition-time loop, not a container feature.

## 1. Explicit registration

Start with the simplest mechanism, no discovery at all.

**Console** — Symfony's `ContainerCommandLoader` accepts any PSR-11 container,
so commands are resolved lazily through Kaly DI when invoked, never at boot:

```php
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\CommandLoader\ContainerCommandLoader;

$definitions->set(
    Application::class,
    static function (ContainerInterface $c): Application {
        $app = new Application('My Application');

        $app->setCommandLoader(
            new ContainerCommandLoader($c, [
                'app:import' => ImportCommand::class,
                'app:cleanup' => CleanupCommand::class,
            ]),
        );

        return $app;
    },
);
```

Command classes are plain concrete classes: Kaly DI autowires their
constructor dependencies. `bin/console` is then two lines:

```php
$container = (require __DIR__ . '/../config/definitions.php')->createContainer();
$container->get(Application::class)->run();
```

**EventDispatcher**:

```php
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

$definitions
    ->set(EventDispatcher::class, static function (ContainerInterface $c): EventDispatcher {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($c->get(AuditSubscriber::class));
        return $dispatcher;
    })
    // Consumers type against the interface; the alias makes them the same service.
    ->alias(EventDispatcherInterface::class, EventDispatcher::class);
```

**Twig** follows the same shape — `addExtension($c->get(...))` in the
`Environment` factory.

## 2. Organizing a modular application

A modular structure validated in practice:

```
config/
    definitions.php     # composition root
    modules.php         # explicit module registry: name => [dir, ns]
modules/
    Blog/
        config.php      # module composition root: its own Definitions
        src/
            Command/
            Subscriber/
            Twig/
    Admin/
        config.php
        src/
            Command/
            Subscriber/
```

Each module ships its own `config.php` returning a `Definitions` instance. The
composition root merges them additively — two modules defining the same
service id is a conflict and fails at composition, which keeps ownership
explicit:

```php
foreach ($modules as $module) {
    $definitions->merge(require $module['dir'] . '/../config.php');
}
```

The registries (command map, dispatcher, twig environment) are each assembled
in **one factory at the composition root**, iterating the declared modules.
No tags are needed for independent module contributions: aggregation lives in
exactly one place, in plain PHP, and module load order is the order you wrote
in `modules.php` — visible and controllable.

One deliberate consequence: where ordering carries application semantics
(middlewares, security voters), prefer explicit lists over any form of
discovery. Ordering is an architectural decision; it should not depend on
file names.

## 3. Optional runtime discovery

When enumerating entries becomes tedious, a small typed discovery helper
scans module directories at composition time. The helper is application code —
not part of Kaly DI:

```php
$subscribers = Classes::discover(
    directory: __DIR__ . '/modules/Blog/src/Subscriber',
    namespace: 'App\\Blog\\Subscriber',
    type: EventSubscriberInterface::class,
); // list<class-string<EventSubscriberInterface>>, deterministic order

foreach ($subscribers as $class) {
    $dispatcher->addSubscriber($c->get($class));
}
```

Its contract is deliberately small:

- directories, namespaces and target types are explicit;
- results are deterministic (sorted);
- no instantiation during discovery — class names only;
- invalid PSR-4 mappings and duplicate command names fail explicitly;
- no implicit scan of `vendor/`.

For console commands, `#[AsCommand]` provides the name; discovery builds the
`name => class` map `ContainerCommandLoader` expects, failing on duplicates.

Runtime discovery is the natural choice for small applications and for
development: no cache, no generation step, no invalidation problem. A new
command is visible immediately.

## 4. Optional build-time discovery

At scale, scanning directories and autoloading every candidate class on every
request costs real time. Measured on a demo application with ~300 classes
spread over two modules:

| Mode | Discovery cost per request (fresh PHP process) |
| --- | --- |
| Runtime scan | ~7.7 ms |
| Generated manifest | ~0.05 ms |

The important design point: **both modes produce exactly the same metadata**,
consumed by the same composition factories. Discovery is a data source, not a
wiring difference:

```
Runtime discovery     simple filesystem scan, immediate changes
Build-time discovery  composer hook, generated manifest, no runtime scan
        │
        ▼
Discovery metadata    command map · subscriber ids · extension ids
        │
        ▼
Same composition factories — same container, same services, same behavior
```

The manifest is a plain PHP artifact, generated with
[composer/class-map-generator](https://github.com/composer/class-map-generator)
(which parses the sources the way Composer itself does):

```php
// var/build/discovery.php — generated, do not edit
return [
    'commands' => [
        'blog:import' => ImportCommand::class,
    ],
    'subscribers' => [
        AuditSubscriber::class,
    ],
    'twig' => [
        BlogExtension::class,
    ],
];
```

Mode selection is explicit, and a missing artifact is a deployment error —
never a silent fallback to scanning:

```php
$discovery = match (getenv('APP_DISCOVERY') ?: 'scan') {
    'scan' => scanModules($modules),
    'build', 'manifest' => is_file($manifestPath)
        ? require $manifestPath
        : throw new RuntimeException("Missing discovery manifest: run `composer dump-autoload`."),
    default => throw new RuntimeException('Unknown discovery mode.'),
};
```

Generation hooks into Composer's normal lifecycle — no plugin needed for an
application:

```json
{
    "scripts": {
        "discovery:dump": "@php bin/discover.php",
        "post-autoload-dump": [
            "@discovery:dump"
        ]
    }
}
```

If the generator is a dev dependency, generate the manifest during the build
step, before preparing the production install without dev dependencies.

## 5. Leveraging Composer

Why rediscover at runtime what Composer already indexes at build time? Three
complementary options, none mandatory:

| Tool | Use |
| --- | --- |
| Composer classmap (`$loader->getClassMap()` with an optimized autoloader) | Reuse the class list Composer already indexed |
| [composer/class-map-generator](https://github.com/composer/class-map-generator) | Generate candidate classes from sources, filtered by type (interface or parent class) |
| [composer-attribute-collector](https://github.com/olvlvl/composer-attribute-collector) | Discover services identified by attributes — `#[AsCommand]`, `#[AsEventListener]`, `#[Route]` — with zero runtime reflection |

The attribute collector is excellent for attribute-backed discovery —
`Attributes::findTargetClasses(AsCommand::class)` gives the command map
directly — but it cannot discover by interface or inheritance. Type-based
discovery stays in the classmap/manifest camp, which also keeps marker
interfaces free of artificial `#[Discover]` attributes: the interface already
expresses the role.

This is **not** container compilation. Only the metadata feeding the
composition is prebuilt — the container itself stays exactly the same small
runtime object.

## 6. Runtime context and controller invocation

Building a small HTTP kernel with Kaly DI means distinguishing two kinds of
action arguments:

- **service dependencies**, resolved by the injector;
- **runtime context** — the current request, route parameters — which must be
  provided explicitly by the dispatcher and must never come from the
  container.

This matters because `Injector::invoke()` is strict: unknown named arguments
are rejected, and a concrete `Request` type would otherwise be *autowired*
into a fresh, empty instance — concrete classes are autowirable. Match the
action signature and supply context explicitly:

```php
$controller = $injector->make(ArticleController::class);

// Only what the action declares: route parameters by name,
// the current request by type.
$response = $injector->invoke(
    $controller->show(...),
    request: $request,
    id: $id,
);
```

The strictness is a feature: a typo in a route parameter name surfaces as an
explicit error instead of silently falling back to a default.

## Choosing a level

| Level | Approach | When |
| --- | --- | --- |
| 0 | Explicit registration | Few services |
| 1 | Runtime scan | Modular applications, development |
| 2 | Generated manifest | Larger applications, optimized production |

There is no obligation to move up. An application can use a manifest for its
commands, an explicit list for its middlewares and a scan for its Twig
extensions — each registry is an independent composition decision.

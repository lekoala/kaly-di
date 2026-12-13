# Injecting Collections

Some services consume several implementations of the same interface: a
pipeline of middlewares, a registry of handlers, a set of formatters. Kaly DI
has no tags, no collection type and no `reference()` helper — because configured
closures already express all of it in plain PHP. This recipe shows how, and
explains why no dedicated API is needed.

## Injecting a list of services

The classic case: a service receiving an ordered list of implementations.

```php
final readonly class Pipeline
{
    /** @param list<MiddlewareInterface> $middlewares */
    public function __construct(
        private array $middlewares,
    ) {}
}
```

A configured closure resolves each service when the consumer is built:

```php
use Psr\Container\ContainerInterface;

$definitions->parameters(
    Pipeline::class,
    middlewares: static fn (ContainerInterface $c) => [
        $c->get(AuthenticationMiddleware::class),
        $c->get(AuthorizationMiddleware::class),
    ],
);
```

The list of ids is configuration. Extract it, and the closure collapses to a
single `array_map` over the container:

```php
$middlewares = [
    AuthenticationMiddleware::class,
    AuthorizationMiddleware::class,
];

$definitions->parameters(
    Pipeline::class,
    middlewares: static fn (ContainerInterface $c) =>
        array_map($c->get(...), $middlewares),
);
```

Ordering is exactly the order you write: middleware order is an architectural
decision and stays explicit in the configuration, never an accident of file
names or registration order scattered across the codebase.

## Injecting named collections

Keys are preserved (`array_map` over a single array keeps string keys), and the
ids can be any service ids — not only class names:

```php
$handlers = [
    'email' => EmailHandler::class,
    'sms' => SmsHandler::class,
    'push' => 'push.handler', // a custom service id works too
];

$definitions->parameters(
    NotificationService::class,
    handlers: static fn (ContainerInterface $c) =>
        array_map($c->get(...), $handlers),
);
```

The consumer receives `['email' => ..., 'sms' => ..., 'push' => ...]` and can
look handlers up by name.

## Referencing a named service

When a constructor parameter is typed as an interface but you want one specific
service id, the same mechanism applies:

```php
$definitions->parameters(
    AuditService::class,
    logger: static fn (ContainerInterface $c) =>
        $c->get('logger.audit'),
);
```

## When are services resolved?

The closure runs when the consumer is constructed, and `get()` inside it
resolves each entry at that point. Choose the shape that matches your needs:

| Mechanism | Resolution |
| --- | --- |
| Array of instances | When the array is built |
| Configured closure with `array_map()` | When the consuming service is constructed |
| Configured closure returning a generator | During iteration |

For a consumer accepting an `iterable`, resolution can even be deferred to
iteration time:

```php
$definitions->parameters(
    Pipeline::class,
    middlewares: static function (ContainerInterface $c) use ($middlewares): iterable {
        foreach ($middlewares as $id) {
            yield $c->get($id);
        }
    },
);
```

Beware the PHP generator lifecycle: a generator can only be iterated once.
If the consumer — or anything it passes the iterable to — may iterate twice,
materialize the collection (`iterator_to_array`, or the plain `array_map`
form) instead of yielding.

## Why no `reference()`, `collect()` or tags?

A `collect()` helper would only be syntactic sugar for exactly the closure
above:

```php
// What collect([A::class, B::class]) would do — nothing more:
$definitions->parameters(
    Pipeline::class,
    middlewares: static fn (ContainerInterface $c) => array_map($c->get(...), [A::class, B::class]),
);
```

The explicit form is already compact, statically analyzable, and — unlike a
dedicated configuration language — lets you reorder, filter, map keys or mix
service ids and factories freely:

```php
$definitions->parameters(
    Pipeline::class,
    middlewares: static fn (ContainerInterface $c) => [
        $c->get(AuthenticationMiddleware::class),
        ...array_map($c->get(...), $optionalMiddlewares),
        new FinalFallbackMiddleware(), // not even a service: plain PHP
    ],
);
```

> Collections are ordinary PHP values. Configured closures let you decide
> which services belong to a collection, how they are ordered, and when they
> are resolved, without introducing a separate configuration language.

Tags in other containers answer a different question — *how do independent
modules contribute to a shared registry?* — which is a composition concern,
not a container one. See [Using Symfony components](./symfony-components.md)
for how module contributions are assembled at the composition root.

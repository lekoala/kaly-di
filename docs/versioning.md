# Versioning

kaly-di follows [SemVer](https://semver.org). Before 1.0, a minor release may
break; after 1.0, only a major does. This page states what the promise covers,
so that "breaking" has a precise meaning before and after 1.0.

Stabilization started with `0.5`. The remaining contract changes are listed
in [UPGRADE.md](../UPGRADE.md). Real compositions such as Kaly validate
that API against their own suites before `1.0` freezes it.

## Tiers

Every public symbol belongs to one of two tiers:

| Tier | Meaning | How to recognize it |
|---|---|---|
| **API** | Stability promised in `1.x` | Everything public that is not `@internal` |
| **Accessible internal** | Public only because the plumbing needs it; may change in any release | `@internal` on the class or method |

Using an `@internal` symbol from an application is a friction to report:
either kaly-di exposes a supported API for the need, or the usage goes away.
`@internal` does not forbid the test suite: tests may inspect internals to
verify a contract.

## Promised API

- `Container` (final): the constructor, `get()`, `has()`.
- `Injector` (final): the constructor, `invoke()`, `make()`.
- `Definitions` (final): configuration — `create()`, the constructor,
  `bind()`, `instance()`, `factory()`, `alias()`, `bindConvention()`,
  `parameter()`, `parameters()`, `defaults()`, `parametersFromEnv()`,
  `callback()`, `rebind()`, `remove()`, `merge()`, `createContainer()`; and the
  read API — `has()`, `definitionFor()`, `aliasFor()`, `parametersFor()`,
  `callbacksFor()`.
- `Deferred` (final): the constructor. Its container-side evaluation is a
  behavioral contract of `Definitions` parameters, not of `Injector`.
- `EnvParameters` (final): `map()`.
- `Reflection` (`@api`): `tryClass()`, `getParameterTypes()`,
  `getParameterScalarType()`, `getParameterClassName()`,
  `getParameterClassNames()`, `getParameterClass()`,
  `getClassName()`, `getShortClassName()`, `getClassNamespace()`.
- Exceptions, all final: `ContainerException`,
  `ReferenceNotFoundException`, `DefinitionException`,
  `CircularReferenceException`, `UnresolvableParameterException` with its
  structured accessors `getParameterName()`, `getObjectId()` and
  `getResolutionPath()`. Each implements the PSR-11 marker interface it
  belongs to, so generic consumers can keep catching those.

Behavioral contracts count as API as much as symbols: `get()`/`has()`
semantics, id normalization, the resolution precedence, the sharing model
(shared per container, fresh via the Injector), and the exception rules —
`NotFoundExceptionInterface` only for the requested id, every other failure
normalized by `get()` (see [architecture](./architecture.md)).

Environment mapping is a behavioral contract too: the explicit prefix and the
camelCase-to-UPPER_SNAKE_CASE conversion, the strict `string`/`int`/`float`/
`bool` conversions, the distinction between absent, empty and explicit null,
the source precedence (`$_ENV` over `getenv()`, an explicit array as the only
source), and the fact that only present variables are mapped. It runs during
composition; resolution never reads the environment.

## Not promised

- No subclassing: `Container`, `Definitions` and `Injector` are final.
  Customization goes through `Definitions`, not through inherited hooks.
- No compiled container, no scopes, no ahead-of-time graph validation, no
  autowiring of intersection types: these are design decisions, not pending
  features (see [architecture](./architecture.md)).
- No environment loading: `EnvParameters` only reads the process environment
  when an application asks for it, never during resolution. It never parses a
  `.env` file, reads `$_SERVER`, calls `putenv()` or generates `.env.example`.
  Arrays, enums, complex unions and per-parameter override maps remain
  explicit configuration.
- Everything marked `@internal`: `Parameters`, `ArgumentGuard`, `TypeMatcher`,
  `ReflectionCache`, `DefinitionGuard`, `DefinitionMerger`, `AliasValidator`,
  `ConventionRule`, `FactoryDefinition`, `ServiceDelegator`, and the
  `Definitions` plumbing (`snapshot()`, `allParametersFor()`,
  `callbacksForClass()`, `conventionCandidates()`, `expand()`), plus
  `Deferred::resolve()`.

## Supported versions

| Dependency | Promised |
|---|---|
| PHP | `^8.3` |
| `psr/container` | `^1.1.2 \| ^2.0.2` |

CI runs the suite on PHP 8.3, 8.4, 8.5 and 8.6, with the lowest supported
dependencies on 8.3, in both assertion modes (`zend.assertions=1` and `-1`):
production behavior must never depend on assertions.

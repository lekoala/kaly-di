# PR1–PR2 cumulative optimization report

This report records the measured effect of PR1 (parameter-resolution fast paths) and
PR2 (resolve once through `locateEntry`/`resolveAvailable`) without adding new runtime
configuration, persistent cache, public API or benchmark protocol changes.

Reference files (same benchmark protocol v1, same machine and recorded runtime fields):

- `bench/results/baseline-0.7.1.json` — unmodified 0.7.1 source tree.
- `bench/results/baseline-0.7.1-pr2.json` — post-PR2 source tree snapshot.
- `bench/results/baseline-0.7.1-pr2.json` includes raw per-sample values and source/executed tree hashes.

Reproduce the comparison:

```sh
php bench/compare.php bench/results/baseline-0.7.1.json bench/results/baseline-0.7.1-pr2.json
```

## Unprofiled results (median, assertions=1, OPcache CLI=1, 5 samples)

| Scenario | 0.7.1 | Post-PR2 | Delta |
| :--- | ---: | ---: | ---: |
| Autowire N=50, warm resolution | 126.45 us | 80.44 us | -46.01 us (-36.4 %) |
| Autowire N=500, warm resolution | 1263 us | 851.92 us | -411.01 us (-32.5 %) |
| Autowire N=500, cold reflection cache | 1411 us | 992.23 us | -418.35 us (-29.7 %) |
| Realistic N=50, warm resolution | 159.23 us | 113.55 us | -45.68 us (-28.7 %) |
| Realistic N=500, warm resolution | 1639 us | 1177.01 us | -461.85 us (-28.2 %) |
| Realistic N=500, cold reflection cache | 1732 us | 1301 us | -431.09 us (-24.9 %) |
| Explicit N=500, warm resolution | 801.35 us | 581.60 us | -219.75 us (-27.4 %) |
| Shared non-canonical access, realistic N=50 | 778.3 ns | 570.8 ns | -207.4 ns (-26.7 %) |
| Shared canonical access | ~29 ns | ~29 ns | unchanged |

## Structural work removed (zendtop, realistic N=50, 100 resolutions)

Profile wall time includes bootstrap and active-profiler overhead and is not used as an
elapsed-time claim; call counts and work reductions are the evidence here.

| Operation | 0.7.1 profile | PR1 profile | PR2 profile | Cumulative |
| :--- | ---: | ---: | ---: | ---: |
| Kaly function calls | 339,534 | 308,120 | 229,037 | -32.5 % |
| `Parameters::candidates` | 8,888 | 0 | 0 | removed |
| `Reflection::getParameterTypes` | 8,888 | 0 | 0 | removed |
| `Container::has` | 14,443 | 14,443 | 0 | internal direct lookup |
| `Container::get` | 10,403 | 10,403 | 1,515 | -85.4 % |
| `Definitions::has` | 22,725 | 22,725 | 9,595 | -57.8 % |
| `DefinitionGuard::normalizeId` | 57,307 | 57,307 | 34,380 | -40.0 % |
| `ReflectionCache::key` | 28,466 | 28,466 | 17,255 | -39.4 % |
| `ReflectionCache::canonicalName` | 9,347 | 9,347 | 3,590 | -61.6 % |
| `ReflectionCache::reflection` | 10,837 | 10,837 | 8,110 | -25.2 % |
| `Container::isAutowirable` | 6,262 | 6,262 | 3,535 | -43.5 % |

PR2 call counts were measured before the final consolidation commit (same resolution
path; the consolidation only moved the union candidate branch back to `get()` and
simplified a local variable).

## Cache ablations after PR2

Bypassing `ReflectionCache` families remains clearly measurable: reflection cache
~+14–22 % warm resolution, names cache modest (~2–8 % warm, higher on non-canonical
access), all caches ~+15–21 % warm. The cache remains justified; no cache structure change
was made.

## Residual metadata interpretation (no PR3 implementation)

An all-internals profile after PR2 shows recurring immutable metadata interpretation per
realistic N=50 graph: ~98 `ReflectionParameter::getType` calls (~10 KB allocated),
~98 `ReflectionParameter::getDeclaringClass` (~9.2 KB), ~155 `getName`, ~122 `isVariadic`,
~98 `isPassedByReference`, and ~88 `TypeMatcher::className` calls. The unconditional
`ReflectionClass::getParentClass()` calls from 0.7.1 are gone. Prepared parameter metadata
was therefore not implemented: the remaining opportunity is documented, while PR1/PR2
already removed the duplicate lookups and the existing reflection cache stays useful.

## Validation

- `composer test`: 515 tests, 2275 assertions, PHPStan/Mago/API snapshot OK.
- `composer phpunit:prod`: 515 tests, 6 skipped.
- `php bench/run.php --verify`: graph/scenario invariants, dependency injection identity,
  shared Clock identity, and unused-factory laziness verified.

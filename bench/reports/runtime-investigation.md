# Kaly DI — Runtime Cost Investigation (Initial Report)

No production optimization was implemented. `src/` is unchanged; this report is based on the reproducible harness in `bench/` and on zendtop profiles captured in `.tmp/investigation/`.

## Environment and method

- PHP 8.6.0 CLI (NTS, macOS arm64), OPcache JIT disabled (`opcache.jit=disable`), GC disabled for timing stability.
- zendtop v0.2.0 built from source in an isolated temporary directory (not added to `composer.json` or `vendor/`).
- Unprofiled timings use `hrtime()`, median of 5 samples (9 for the final ablation comparison), with class fixtures preloaded and reference metadata warmed unless explicitly labelled cold. Cold-cache measurements call `ReflectionCache::clear()` before each measured resolution; true cold-process measurements use fresh PHP processes.
- Fixtures are deterministic generated classes: binary-tree graphs of 10, 50, 200 and 500 instantiated services; concrete autowiring with no definitions; exhaustive explicit self-bindings (`bind(Class, Class)` for every node); realistic mixed configuration (interfaces bound, aliases, factories, configured scalar parameters, plus one shared `Clock` injected into every service); 0/100/500 declared-but-unused services; manual PHP `new` instantiation as lower bound.

## 1. Lifecycle cost breakdown (unprofiled, assertions=1, OPcache CLI=1)

Median ns/op; all resolution numbers are per full graph construction (50 services for realistic includes the shared Clock).

| Workload | N | Definition build | New container | First resolution warm cache | First resolution cold cache | Fresh container + resolve | Shared reuse canonical | Shared reuse non-canonical | Manual `new` |
| :--- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Autowire | 10 | 0.08 us | 72.8 ns | 23.88 us | 26.39 us | 23.62 us | 30.2 ns | 0.80 us | 0.41 us |
| Autowire | 50 | 0.07 us | 73.3 ns | 124.65 us | 136.40 us | 123.49 us | 30.7 ns | 0.78 us | 2.04 us |
| Autowire | 200 | 0.08 us | 74.4 ns | 497.04 us | 552.32 us | 497.62 us | 31.2 ns | 0.80 us | 9.47 us |
| Autowire | 500 | 0.08 us | 73.9 ns | 1288.76 us | 1409.70 us | 1291.93 us | 29.6 ns | 0.78 us | 24.17 us |
| Explicit self-bindings | 10 | 4.71 us | 74.7 ns | 14.76 us | 15.29 us | 14.69 us | 29.4 ns | 0.54 us | 0.41 us |
| Explicit self-bindings | 50 | 23.35 us | 74.4 ns | 76.89 us | 80.16 us | 75.91 us | 31.2 ns | 0.54 us | 1.97 us |
| Explicit self-bindings | 200 | 93.62 us | 75.1 ns | 303.53 us | 319.05 us | 306.43 us | 29.5 ns | 0.55 us | 9.45 us |
| Explicit self-bindings | 500 | 240.70 us | 74.3 ns | 828.33 us | 831.39 us | 788.60 us | 29.4 ns | 0.55 us | 23.91 us |
| Realistic mixed | 10 | 3.03 us | 76.8 ns | 28.95 us | 31.71 us | 28.66 us | 29.3 ns | 0.77 us | 0.40 us |
| Realistic mixed | 50 | 14.80 us | 78.3 ns | 154.19 us | 168.20 us | 152.04 us | 29.3 ns | 0.78 us | 1.91 us |
| Realistic mixed | 200 | 59.63 us | 77.0 ns | 644.79 us | 689.87 us | 626.46 us | 29.4 ns | 0.80 us | 10.45 us |
| Realistic mixed | 500 | 149.50 us | 77.6 ns | 1650.70 us | 1736.67 us | 1636.68 us | 29.4 ns | 0.80 us | 27.81 us |

Key observations:

- Resolution scales linearly (~2.5 us/service autowire, ~3.3 us/service realistic at N=500) versus 48–56 ns/service manual `new` — roughly 54–60x the manual lower bound.
- Container construction with shared definitions is ~75 ns and allocates ~128 bytes (profile `Container::__construct`, 10k calls, 1.25 MB self allocation); it does not copy definitions arrays eagerly (copy-on-write).
- Canonical shared reuse is ~29 ns; a non-canonical spelling of the same cached id is ~0.78 us (27x slower) and in the profile executes 464k function calls for 20k accesses versus 24k for canonical access.
- Warm-cache first resolution is ~5–9% faster than repeated cold reflection-cache resolution at N=500 (e.g. autowire 1289 -> 1410 us); explicit definitions are almost unaffected by the reflection cache cold delta.
- True cold process (`cold-process.php`, fresh CLI process, fixtures preloaded before timing) is dominated by composer/vendor load (~20 ms) and fixture compilation (~12 ms); Kaly's first resolution is 1.2–3.8 ms because of lazy class autoload plus cold metadata. A cold process N=50 autowire graph takes 2.08 ms first resolution versus 125 us warm (16.6x), and N=500 3.69 ms versus 1.29 ms warm (2.9x). Full cold-process table is in `.tmp/investigation/cold-process.json`.
- Repeated unused declarations (0/100/500): definition build 2.97 -> 46.91 -> 221.70 us (assertions on), while container creation (~77 ns), first resolution (~29–31 us), and shared reuse (~29 ns) are unchanged. Profile `unused_resolve_0` vs `unused_resolve_500` has identical resolution call counts; only the pre-resolution definition build differs.
- Injector (unprofiled): `make(leaf)` 231 ns vs manual new 23 ns (10x); `make(consumer with shared dep)` 785 ns vs manual 53 ns (15x); `invoke(closure)` 1324 ns vs direct call 21 ns (64x).

### Assertion and OPcache matrix

- `zend.assertions=1` vs `-1` changes composition cost, not resolution. Example N=500 explicit self-binding build: 240.70 us -> 62.17 us (3.9x); realistic: 149.50 -> 57.54 us (2.6x); unused 500: 221.70 -> 109.44 us (2.0x). Resolution/shared reuse numbers are unchanged within noise.
- `opcache.enable_cli=1` vs `0` in the warm in-process benchmark changes hot phases by only ~1–4% (code is already compiled before timing); e.g. realistic N=500 warm 1650.70 vs 1708.46 us. In a one-shot cold process OPcache CLI is actually slower (autoload ~20 ms vs ~11 ms, fixtures ~12 ms vs ~7 ms) because the optimizer/compile pass is paid per process and not amortized; this is expected for CLI one-shot measurement and is not a container cost.
- JIT was disabled; no generated factories/compilers/persistent caches were involved.

## 2. zendtop profile results

Profiler overhead (`zendtop bench --runs=5`): realistic warm N=50 2000 iterations — raw 430.96 ms, idle extension 439.43 ms (+2.0%), active profiling 706.78 ms (+64.0%). Injector invoke 100k iterations — raw 242.34 ms, idle 253.59 ms (+4.6%), active 313.50 ms (+29.4%). Active profile times below are therefore used for ranking and call counts; elapsed claims use unprofiled runs.

### Most expensive functions by exclusive (self) time — realistic N=50 warm, 100 repeated graphs (+1 warm-up)

Includes process bootstrap; Kaly functions account for 31.09 ms of 69.05 ms profiled wall (the rest is Composer/bootstrap and observed overhead).

| Function | Self time | Calls | Per graph |
| :--- | ---: | ---: | ---: |
| `Container::hasEntry` | 2.903 ms | 15,251 | 151.0 |
| `Parameters::resolveParameters` | 2.319 ms | 4,545 | 45.0 |
| `Definitions::has` | 2.040 ms | 22,725 | 225.0 |
| `Parameters::candidates` | 2.027 ms | 8,888 | 88.0 |
| `Container::build` | 1.774 ms | 5,050 | 50.0 |
| `Container::resolve` | 1.540 ms | 5,555 | 55.0 |
| `Parameters::resolveSingleParameter` | 1.527 ms | 8,888 | 88.0 |
| `DefinitionGuard::normalizeId` | 1.381 ms | 57,307 | 567.4 |
| `ReflectionCache::key` | 1.078 ms | 28,466 | 281.8 |
| `Container::get` | 1.058 ms | 10,403 | 103.0 |
| `ReflectionCache::reflection` | 1.033 ms | 10,837 | 107.3 |
| `ReflectionCache::canonicalName` | 0.914 ms | 9,347 | 92.5 |
| `DefinitionGuard::mergeConfiguredParameters` | 0.871 ms | 4,545 | 45.0 |
| `Container::has` | 0.850 ms | 14,443 | 143.0 |
| `Container::isAutowirable` | 0.837 ms | 6,262 | 62.0 |
| `TypeMatcher::className` | 0.718 ms | 8,888 | 88.0 |

Category shares of observed Kaly self time (profiled): Parameters/Reflection/TypeMatcher/ArgumentGuard 43.4%, Container 36.0%, Definitions/configuration helpers 20.6%. Autowire N=50 is similar (Parameters 42.9%, Container 38.7%, Definitions 18.4%); explicit self-bindings shift it to Container 42.6%, Definitions 24.3%, Parameters 33.0%.

### Most frequently executed functions — per graph, realistic N=50 warm

| Function | Calls/graph (warm) | Calls/graph (cold cache) |
| :--- | ---: | ---: |
| `DefinitionGuard::normalizeId` | 567.4 | 569.0 |
| `ReflectionCache::key` | 281.8 | 313.8 |
| `Definitions::has` | 225.0 | 225.0 |
| `Container::hasEntry` | 151.0 | 151.0 |
| `Container::has` | 143.0 | 143.0 |
| `Container::build` | 50.0 | 50.0 |
| `ReflectionCache::reflection` | 107.3 | 137.0 |
| `Container::get` | 103.0 | 103.0 |
| `Definitions::aliasFor` | 101.0 | 101.0 |
| `ReflectionCache::canonicalName` | 92.5 | 94.8 |
| `Parameters::candidates` / `resolveSingleParameter` / `TypeMatcher::className` | 88.0 each | 88.0 each |
| `Parameters::resolveParameters` / `mergeConfiguredParameters` | 45.0 each | 45.0 each |
| `ReflectionCache::classHierarchy` | 20.0 | 20.0 |

The all-internals view adds per graph (~51 graphs): 964 `array_key_exists`, 851 `ltrim`, 370 `strtolower`, 98 `ReflectionParameter::getType`, 98 `ReflectionParameter::getDeclaringClass`, 88 `ReflectionClass::getParentClass`, 155 `ReflectionParameter::getName`, 122 `ReflectionParameter::isVariadic`, 98 `ReflectionParameter::isPassedByReference`.

### Allocation-heavy paths

Realistic N=50 profile claims 12.83 MB allocated over 101 graph resolutions (~127 KB/graph, ~2.5 KB per service) in temporary refcounted values; top self-allocation functions:

| Function | Self allocation (101 graphs) | Share of claimed allocation |
| :--- | ---: | ---: |
| `Reflection::getParameterTypes` | 2,777.5 KB | 21.6% |
| `Parameters::candidates` | 2,221.9 KB | 17.3% |
| `Parameters::resolveSingleParameter` | 1,874.8 KB | 14.6% |
| `Parameters::resolveParameters` | 1,661.8 KB | 12.9% |
| `DefinitionGuard::mergeConfiguredParameters` | 1,365.1 KB | 10.6% |
| `ReflectionCache::key` | 1,112.0 KB | 8.7% |

All-internals allocation breakdown additionally attributes: `strtolower` 738 KB, `ReflectionParameter::getType` 508 KB, `ReflectionParameter::getDeclaringClass` 469 KB, `array_replace` 247 KB, `array_keys` 108 KB, `implode` 102 KB, `ReflectionClass::newInstanceArgs` 90 KB. These are allocation churn observations, not peak heap growth (peak memory is dominated by Composer/fixtures, ~7.2–7.4 MB in profiles).

### Call trees

Abbreviated representative call tree (`.tmp/investigation/call-tree-resolve-realistic-50.txt`):

```text
Container::get (101 calls, incl 33.14 ms)
  Container::resolve (101, 32.53 ms)
    Container::build (101, 32.47 ms)
      Container::resolveConstructorArguments (101, 32.39 ms)
        Parameters::resolveParameters (101, 31.74 ms)
          Parameters::resolveSingleParameter (303, 31.24 ms)
            Parameters::fromContainer (303, 30.31 ms)
              Container::get (303, 30.28 ms)
                Container::resolve (202, 29.98 ms)
                  Container::build (101, 19.36 ms)
                  Container::get (101, 10.51 ms)
                  Container::configure (101, 0.03 ms)
                  Definitions::aliasFor (202)
                Container::has (202)
                Container::canonicalId (202)
            Parameters::candidates (303, 0.88 ms) -> Container::has -> hasEntry
          ArgumentGuard::assertNoReferenceParameters (101)
          ArgumentGuard::finalize (101)
      ReflectionCache::reflection (101)
      Definitions::expand (101)
      ConventionRule::classFor (101)
  Container::has (101) -> hasEntry -> isAutowirable -> ReflectionCache reflection/tryReflection
  Container::canonicalId (101) -> canonicalName + Definitions::has
```

Injector invoke call tree (`.tmp/investigation/call-tree-injector-invoke.txt`) shows `Injector::invoke` -> `Parameters::resolveParameters` -> `normalizeArguments` (`partitionArguments`, `assertNoUnknownNamedArguments`, `assertValueMatchesParameter`) + `resolveSingleParameter`/`candidates`/`TypeMatcher::className` + `fromContainer` -> `Container::get`.

### Before/after profile diffs

Diffs are in `.tmp/investigation/diffs/*.md` (zendtop `diff --markdown`). Because process bootstrap dominates wall time in short one-graph captures, they are used for call/work deltas, not for elapsed-time claims:

- Names-cache bypass vs baseline (`allint_realistic_50` -> `..._ablate_names`): `canonicalName` self 590 -> 911 us, `ReflectionClass::__construct` 100 -> 4,792 calls (4,692 extra), `key` calls 14,416 -> 9,669, `array_key_exists` 49,171 -> 44,424.
- Reflection-cache bypass vs baseline: `ReflectionFunctionAbstract::getParameters` 44 -> 8,364 calls, `ReflectionClass::getConstructor` 45 -> 8,619, `ReflectionClass::__construct` 100 -> 13,366; `reflection()` calls 5,487 -> 8,619 because cache hits no longer collapse repeated lookups.
- Hierarchy-cache bypass vs baseline: `classHierarchy` self 155.7 -> 415.1 us, `key` calls 14,416 -> 13,396; added internal `class_implements`/`class_parents` work.
- Warm vs cold reflection-cache profile (`allint_realistic_50` vs `allint_realistic_50_cold`): cold adds `ReflectionCache::clear` (50 calls) and increases reflection/classHierarchy miss work; the unprofiled cold-cache penalty is ~5–9% at N=500, not the dominant cost.
- Autowire vs explicit self-bindings profile (same N=50, 100 graphs): Kaly total calls 308,910 vs 214,215 (-30.6%), Kaly self 25.36 vs 18.58 ms; `ReflectionCache::key` 40,147 vs 5,150, `canonicalName` 15,049 vs 100, `reflection` 15,099 vs 5,050, `definitions->has` 25,048 vs 15,049. This corresponds to the unprofiled 38% faster first resolution for explicit definitions after paying their build cost.

### HTML flamegraphs

Generated in `.tmp/investigation/flamegraphs/`:
`resolve_warm_realistic_50.html`, `allint_realistic_50.html`, `ablate_all_realistic_50.html`, `injector_invoke.html`, `reuse_noncanonical_realistic_50.html`, `cold_process_realistic_50.html`.

## 3. Current ReflectionCache effectiveness

### Microbenchmark per operation

| Metadata family | Warm cache hit | Cold miss (cache cleared) | Raw PHP equivalent |
| :--- | ---: | ---: | ---: |
| Canonical name | 81.6 ns | 138.6 ns | 45.8 ns |
| Reflection object + constructor params | 83.5 ns | 238.0 ns | 121.5 ns |
| Class hierarchy | 87.1 ns | 293.5 ns | 173.9 ns |

Raw equivalents exclude spelling normalization (`ltrim`/`strtolower` keying); canonical-name warm hit is close to / slower than raw `class_exists + new ReflectionClass()->getName()` because every hit still computes the lowercase key and allocates the normalized string.

### Controlled ablation on real workloads (experiment-local copies, assertions=1, OPcache=1)

Bypassing one family at a time (9-sample median; ratio vs baseline). Hierarchy percentages come from three repeated controlled re-runs and the per-lookup microbenchmark (83.4 -> 212.8 ns/lookup when bypassed); the first batch run had system noise, so those re-runs are used for the hierarchy estimate:

| Workload | Names bypass | Reflection bypass | Hierarchy bypass | All bypass |
| :--- | ---: | ---: | ---: | ---: |
| Autowire N=200 warm | +3.2% | +23.8% | 0% (no hierarchy calls) | +25.0% |
| Realistic N=200 warm | +7.0% | +24.0% | ~+1–2% (measured +0.7% repeat; ~80 hierarchy lookups/graph) | +19.2% |
| Realistic N=50 warm | +4.7% | +23.9% | ~+1–2% (20 hierarchy lookups/graph) | +20.5% |
| Realistic N=500 cold cache | +4.2% (N200) | +14.9% (N200) | ~-1–2% (cache miss store overhead without repeat in one graph) | +9.2% (N200) |
| Shared reuse non-canonical | +9–19% | +36–43% | ~0% | +38–44% |
| Injector make consumer | +26.8% | +17.8% | noise | +15.3% |
| Injector make leaf (no called constructor) | ~0% | -6% (cache overhead close to raw trivial reflection) | noise | -3.6% |

Interpretation by lifecycle:

- Cold one-shot execution: names and reflection caches still save work because each class is looked up multiple times within one graph (`has` + `build`, `tryReflection` + `reflection`); hierarchy is normally queried once per distinct class in a graph, so its cache pays miss+store cost with no intra-graph reuse (it can be slightly negative when there is no class_hierarchy repeat).
- Repeated fresh containers in a long-lived process: all three families amortize across containers; reflection is the biggest win (~17–24% of warm resolution), names second (~3–7%), hierarchy modest (~1–2% with the realistic mix; micro lookup 83 -> 213 ns when bypassed).
- Long-lived container shared reuse: reflection cache also accelerates non-canonical `hasEntry` autowirability checks (~36–43%); canonical cached get bypasses all these checks (~29 ns).

## 4. Hypothesis findings

### A. Unnecessary declarations

Explicit self-bindings are not purely wasted work at resolution time: on the same graph, explicit N=500 definition build costs 240.7 us (assertions on) / 62.2 us (off), and first resolution drops from 1288.8 us to 828.3 us (-35.7%, saving 460.5 us per fresh full-graph resolution). The speedup comes from skipping `hasEntry` canonical-name/convention/autowirable checks, reflection lookups in `hasEntry`, and using the direct definition lookup path. Realistic mixed config sits between for resolution but has a wider graph due to the shared Clock; its N=500 warm resolution is 1650.7 us.

Composition-time work that can be eliminated rather than cached: under `zend.assertions=1`, `bind()` performs duplicate canonical-name checks (`writableId`/`isCanonicalId` and then `isClassId`); explicit N=500 builds execute 40,000 `canonicalName` calls for 20,000 binds. Declared-but-unused services add only definition-build cost (~221.7 us for 500 unused with assertions on, ~109.4 us off) and zero resolution/container-creation cost; profile confirms identical resolution call counts. Eliminating truly unused declarations saves composition time, but that is sub-millisecond; optimizing autowiring's availability path would erase the explicit-binding resolution advantage without forcing declarations.

### B. Repeated availability checks

Per realistic N=50 graph: 103 `get()` calls, 143 `has()` calls, 151 `hasEntry()` calls, 225 `Definitions::has()` calls. `has()`/`hasEntry()` account for ~33–36% of top-level resolution inclusive profiled time. `Parameters::candidates()` calls `has()` for each dependency candidate, then `Parameters::fromContainer()` calls `get()`, which for an uncached dependency calls `has()` again before resolving; `get()` also then calls `canonicalId()` which repeats normalization and `Definitions::has`/`canonicalName` already done by `hasEntry`. Explicit bindings bypass most of this (explicit profile: 2,121 Kaly calls/graph vs 3,362 autowire; 99 `hasEntry` still happen but are cheap definition hits). Any change must preserve PSR-11 exception mapping, nullable/default fallback, ambiguity detection, alias chains, factory failures and class-id validation.

### C. Repeated identifier normalization

Realistic N=50 warm per graph: 567 `normalizeId()` calls, 282 `ReflectionCache::key()` calls, 93 `canonicalName()` calls, 225 `Definitions::has()` calls, 101 `aliasFor()` calls. All-internals per graph: 851 `ltrim`, 370 `strtolower`, 964 `array_key_exists`. A non-canonical cached shared access costs 0.78 us and 464k function calls for 20k accesses (vs 24k calls / 29 ns canonical), because the cached-instance fast path is keyed only by the canonical id and every non-canonical access redoes normalization, `hasEntry`, `canonicalName`, and recursive `get(canonical)`. Explicit non-canonical reuse is faster (0.54 us) because it skips `isAutowirable`/reflection checks. Carrying a normalized/canonical id through internal resolution is strongly supported by the profile.

### D. General parameter resolution overhead

`Parameters::resolveParameters` is the top exclusive-time function in realistic warm resolution (2.319 ms profiled) and the whole parameter path (candidates, single-parameter resolution, reflection type conversion, `has`/`get` bridge) is the largest category (~43% of observed Kaly self time). Per graph, 88 candidate/single-parameter resolutions execute 88 `Reflection::getParameterTypes` allocations (27.5 KB/graph, 21.6% of allocation churn), 88 `TypeMatcher::className` calls, and `mergeConfiguredParameters` runs on all 45 constructor resolutions even though only 5/50 services have configured parameters (10.6% of allocation churn, 13.5 KB/graph, mostly `array_replace` on empty lookups). `TypeMatcher::className()` calls `ReflectionClass::getParentClass()` and `strtolower()` unconditionally for every class-typed parameter (88/graph each), even when the type is neither `self` nor `parent`. `ArgumentGuard::assertNoReferenceParameters()` makes a separate pass over every constructor's parameters on every resolution (`isPassedByReference` per parameter). Injector confirms absolute cost: one shared dependency make 785 ns vs 53 ns manual (+732 ns), closure invoke 1.32 us vs 21 ns direct, with `normalizeArguments` (partition, unknown-named check, type validation) accounting for much of invoke.

### E. Reflection metadata interpretation

ReflectionCache saves obtaining reflection objects (ablation shows repeated `ReflectionClass`/`getConstructor`/`getParameters` when bypassed), but even with cache hits, per realistic N=50 graph the resolver repeatedly interprets cached `ReflectionParameter` metadata: ~98 `getType` (10 KB allocated), ~98 `getDeclaringClass` (9.2 KB), 88 `getParentClass`, 155 `getName`, 122 `isVariadic`, 98 `isPassedByReference`, 88 `isBuiltin`, 88 `ReflectionNamedType::getName`. `Reflection::getParameterTypes` returns a fresh array and `getType()`/`getDeclaringClass()` allocate reflection objects on each call. Recurring interpretation work is therefore meaningful, but it is smaller than candidate B/C fast-path savings; any prepared immutable parameter metadata would be a later, higher-complexity step and must not cache configuration-dependent decisions (defaults/nullability/parameter lookup results) in process-global state.

## 5. Ranked optimization candidates (evidence only; none implemented)

| Rank | Candidate | Estimated complexity | Measured relevance |
| ---: | :--- | :--- | :--- |
| 1 | Common parameter path simplification without a second resolver: fast configured-parameter lookup before normalization/array_replace; single-unique-type candidate path avoiding tuple/array churn; fast `TypeMatcher::className` avoiding unconditional `getParentClass`/`strtolower`; fold reference rejection into existing parameter pass where contract allows | Low–Medium | Largest exclusive category (~43% Kaly self time); `mergeConfiguredParameters` 10.6% allocation churn on 90% unconfigured services; `getParameterTypes` 21.6%; `TypeMatcher::className` 88 calls/graph; Injector invoke 64x direct call. Largely independent, testable per change |
| 2 | Carry normalized/canonical id through internal resolution; avoid duplicate availability checks (`candidates->has` then `get->has`; `get->has` then `canonicalId`) while preserving PSR-11 aliases/factories/ambiguity/cycle diagnostics | Medium–High | Non-canonical shared access 27x slower (0.78 us vs 29 ns); 567 `normalizeId`/graph; 282 `key`/graph; `has` path ~33% of resolution inclusive; explicit bindings show 36% faster resolution; highest structural potential but highest semantic risk |
| 3 | Reduce repeated ReflectionCache key/lookups: one lookup in `isAutowirable` instead of `isInstantiable` + `reflection`; avoid duplicate `canonicalName` in `hasEntry`/`canonicalId`; reconsider per-hit `strtolower(ltrim)` key cost while preserving one cache entry per class spelling | Low–Medium | Cache ablation reflection 24% warm, names 7% realistic warm, non-canonical reuse 14–43%; `key` 282/graph, 8.7% allocation; `reflection` 107/graph; no behavior change if identity rules preserved |
| 4 | Definition-construction assertion de-duplication and fast internal definitions lookup | Low | Only affects composition/assertion mode: explicit N=500 build 240.7 us vs 62.2 us production; 40k canonicalName calls for 20k binds; unused500 +218 us; not a steady-state resolution win (production assertions=0 cost small) |
| 5 | Injector::invoke argument-normalization fast path for the common named/no-variadic case | Medium | Invoke 1.32 us vs 21 ns direct (64x); 29.4 MB allocated over 10k invocations; `normalizeArguments`/partition/unknown-check/type-check dominate; must preserve named/positional/variadic/type-error contracts |
| 6 | Prepared immutable parameter metadata for repeated constructor interpretation | Medium–High | Recurring `getType`/`getDeclaringClass`/`getParentClass` and 21.6% allocation churn; meaningful but best attempted after 1–3 reduce the surrounding work; must remain immutable reflection facts only, never configuration decisions |

Do not pursue a compiler, generated factories, persistent cache format or new public abstraction from this baseline: dynamic first resolution is ~2.5–3.3 us/service, shared reuse is already ~29 ns, and bypassing all reflection metadata caches costs only ~20–25% of warm resolution. The remaining cost is mostly repeated dynamic bookkeeping (normalization, availability checks, parameter interpretation and configured-parameter lookup) that can be reduced while keeping the dynamic container model.

## Artifacts

- Benchmark matrix JSON: `.tmp/investigation/bench/assert{1,-1}_opcache{1,0}.json`
- Cold-process JSON: `.tmp/investigation/cold-process.json`
- zendtop profiles: `.tmp/investigation/profiles/*.ztp`
- Profile diffs: `.tmp/investigation/diffs/*.md`
- HTML flamegraphs: `.tmp/investigation/flamegraphs/*.html`
- Ablation results: `.tmp/investigation/ablations/results2/*.json`
- Profiler overhead: `.tmp/investigation/profiler-overhead.txt`
- Call trees: `.tmp/investigation/call-tree-*.txt`
